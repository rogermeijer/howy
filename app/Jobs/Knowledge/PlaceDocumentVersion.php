<?php

namespace App\Jobs\Knowledge;

use App\Enums\AttachmentDecision;
use App\Enums\InterpretationMode;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\SourceKind;
use App\Models\Document;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\EmailAttachment;
use App\Models\Run;
use App\Services\Knowledge\DocumentIntake;
use App\Services\Knowledge\Extraction\TextLanguage;
use App\Services\Knowledge\Placement\DocumentMatcher;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Step 1b, for a version that waits for review: hold it against what is
 * known before anything costs a token.
 *
 * - Its text is already there in another file (saved or exported again):
 *   shared by mail, the mail becomes a source of the existing version and
 *   this copy goes; uploaded, the reviewer is told. A text a person turned
 *   down is put before them again when someone means it to be looked at.
 * - An image that is only decoration, shared by mail, is turned down and
 *   remembered, so it is not read again; unless a person asked for it.
 * - It shares sections or its name with a live document: shared by mail, it
 *   becomes that document's next version, so only what changed is processed
 *   and reviewed; uploaded as a new document, the reviewer is told.
 *
 * Then the rest of the pipeline runs.
 */
class PlaceDocumentVersion extends KnowledgeJob
{
    public function handle(DocumentMatcher $matcher, RunRecorder $steps, DocumentIntake $intake, RunLedger $ledger): void
    {
        $version = DocumentVersion::query()->with(['document', 'sources'])->findOrFail($this->versionId);
        $run = $this->currentRun();
        $extracted = ExtractDocumentText::load($version);
        $continue = true;

        $steps->run($run, RunStepType::Place, function () use ($run, $version, $extracted, $matcher, $intake, $ledger, &$continue): array {
            // Only mail that nobody uploaded on purpose is placed for them.
            $fromMail = $version->sources->isNotEmpty() && $version->sources->every(fn (DocumentSource $source): bool => $source->kind === SourceKind::Mail);
            $alone = $version->document->versions()->count() === 1;

            $asked = $this->isAskedFor($run);

            $same = $version->text_sha256 === null ? null : DocumentVersion::query()
                ->with('document')
                ->where('text_sha256', $version->text_sha256)
                ->whereKeyNot($version->id)
                // Turned down before, it is put before a person once more.
                ->when($asked, fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('rejected_at')->orWhereNotNull('rejection_reason')))
                ->orderByRaw('rejected_at is not null')
                ->orderBy('id')
                ->first();

            if ($same !== null && $fromMail) {
                $this->mergeInto($run, $version, $same, $intake, $ledger);
                $continue = false;

                return ['kind' => 'same_content', 'version_id' => $same->id];
            }

            if (! $extracted->worthKeeping && $fromMail && $run->triggered_by_user_id === null) {
                $this->turnDown($run, $version, $ledger);
                $continue = false;

                return ['kind' => 'decoration'];
            }

            // Nobody said which language a mailed file is in, and the mail's is
            // no guide: read it from the text, before it is chunked and searched.
            $language = $fromMail && $alone ? TextLanguage::guess($extracted->text()) : null;

            if ($language !== null && $language !== $version->document->language) {
                $version->document->update(['language' => $language]);
            }

            $placement = ['kind' => 'new'];

            if ($same !== null) {
                $placement = [
                    'kind' => 'same_content',
                    'document_id' => $same->document_id,
                    'version_number' => $same->version_number,
                    'reason' => (string) __('The same text as :title version :version.', ['title' => $same->document->title, 'version' => $same->version_number]),
                ];
            } elseif ($alone && ($match = $matcher->match($version, $extracted)) !== null) {
                if ($fromMail) {
                    $this->moveTo($version, $match->document, $intake);
                }

                $placement = [
                    'kind' => $fromMail ? 'version' : 'similar',
                    'document_id' => $match->document->id,
                    'version_number' => $match->document->currentVersion?->version_number,
                    'score' => round($match->score, 2),
                    'reason' => $match->reason,
                ];
            }

            $version->update(['placement' => $placement]);

            return [...$placement, 'language' => $language?->value];
        });

        if ($continue) {
            Bus::chain(ProcessDocumentVersion::afterPlacement($version->id, $run->id, $this->afresh))->onQueue((string) config('knowledge.queue'))->dispatch();
        }
    }

    /**
     * Someone means it to be looked at: they added it by hand, sent it to
     * Howy itself or had its mail read again.
     */
    private function isAskedFor(Run $run): bool
    {
        return $run->triggered_by_user_id !== null
            || $run->parent?->trigger === RunTrigger::Manual
            || $run->parent?->reading?->mode === InterpretationMode::Addressed;
    }

    /**
     * The same text is known: every mail that brought this copy becomes a
     * source of the existing version instead, and the copy goes.
     */
    private function mergeInto(Run $run, DocumentVersion $version, DocumentVersion $existing, DocumentIntake $intake, RunLedger $ledger): void
    {
        DB::transaction(function () use ($run, $version, $existing, $intake, $ledger): void {
            foreach ($version->sources as $source) {
                $duplicate = $source->email_id !== null && DocumentSource::query()->where('document_version_id', $existing->id)->where('email_id', $source->email_id)->exists();

                $duplicate
                    ? $source->delete()
                    : $source->update(['document_version_id' => $existing->id, 'document_id' => $existing->document_id]);
            }

            $this->repoint($version, ['decision' => AttachmentDecision::Known, 'document_version_id' => $existing->id]);

            // The run ends at the version it turned out to be, before the copy goes.
            $run->update(['document_version_id' => $existing->id, 'outcome' => RunOutcome::Duplicate]);
            $ledger->complete($run, RunOutcome::Duplicate);

            $this->remove($version, $intake);
        });
    }

    /**
     * Decoration: kept as a rejected version, so the same image sent again
     * is recognised and not read again; the mail says why it was left out.
     */
    private function turnDown(Run $run, DocumentVersion $version, RunLedger $ledger): void
    {
        $reason = (string) __('Only decoration, such as a logo or a banner.');

        Storage::disk($version->disk)->delete(array_values(array_filter([$version->path, $version->extracted_path])));
        $version->update(['rejected_at' => now(), 'rejection_reason' => $reason, 'extracted_path' => null]);

        $this->repoint($version, ['decision' => AttachmentDecision::Ignored, 'reason' => $reason, 'document_version_id' => null]);
        $ledger->complete($run, RunOutcome::Rejected);
    }

    /**
     * The next version of an existing document: renumbered, its files moved
     * along, the document made for it alone removed.
     */
    private function moveTo(DocumentVersion $version, Document $target, DocumentIntake $intake): void
    {
        $placeholder = $version->document;
        $number = (int) DocumentVersion::query()->where('document_id', $target->id)->max('version_number') + 1;
        $disk = Storage::disk($version->disk);
        $directory = "accounts/{$target->account_id}/documents/{$target->id}/v{$number}";

        $moves = [];

        foreach (['path', 'extracted_path'] as $column) {
            $from = $version->{$column};

            if (is_string($from)) {
                $moves[$column] = $directory.'/'.basename($from);
                $disk->move($from, $moves[$column]);
            }
        }

        DB::transaction(function () use ($version, $target, $number, $moves, $placeholder, $intake): void {
            $version->update(['document_id' => $target->id, 'version_number' => $number, ...$moves]);
            DocumentSource::query()->where('document_version_id', $version->id)->update(['document_id' => $target->id]);

            if (! $placeholder->versions()->exists()) {
                $intake->delete($placeholder, keepFacts: false);
            }
        });

        $version->setRelation('document', $target);
    }

    /**
     * The mails' attachments point at what this version became.
     *
     * @param  array<string, mixed>  $changes
     */
    private function repoint(DocumentVersion $version, array $changes): void
    {
        EmailAttachment::query()->where('document_version_id', $version->id)->update($changes);
    }

    private function remove(DocumentVersion $version, DocumentIntake $intake): void
    {
        $document = $version->document;
        Storage::disk($version->disk)->delete(array_values(array_filter([$version->path, $version->extracted_path])));
        $version->delete();

        if (! $document->versions()->exists()) {
            $intake->delete($document, keepFacts: false);
        }
    }
}
