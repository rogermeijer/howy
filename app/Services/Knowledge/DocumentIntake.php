<?php

namespace App\Services\Knowledge;

use App\Enums\DocumentFormat;
use App\Enums\DocumentType;
use App\Enums\Locale;
use App\Enums\RunStatus;
use App\Enums\SourceKind;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\Document;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Runs\DocumentRuns;
use App\Services\Runs\RunLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one way a file enters the knowledge base, uploaded or sent by mail.
 *
 * Every file is known by its sha256, within the account. A file that is
 * already there is never processed again: an upload of it is refused, a mail
 * sharing it is added to it as one more source, which links the document to
 * that conversation as well. A file that was turned down is known too, and
 * stays out until someone means it: by uploading it, by mailing it to Howy
 * itself, or by asking for it (takeInAgain).
 *
 * Storing answers immediately; everything expensive happens on the queue, and
 * a new version is only searched once it is approved.
 */
class DocumentIntake
{
    /**
     * Files written during the current transaction.
     *
     * @var list<string>
     */
    private array $written = [];

    public function __construct(
        private readonly FactSources $facts,
        private readonly DocumentRuns $runs,
        private readonly RunLedger $ledger,
    ) {}

    /**
     * @param  array{title?: string|null, type: string|DocumentType, is_core: bool, language: string|Locale, effective_date?: string|null}  $attributes
     */
    public function newDocument(string $path, string $filename, IntakeSource $source, array $attributes): DocumentVersion
    {
        $sha256 = $this->hash($path);

        return $this->known($sha256, $source) ?? $this->transaction($sha256, $source, function () use ($path, $filename, $source, $attributes, $sha256): DocumentVersion {
            $title = $attributes['title'] ?? null;

            $document = Document::create([
                'title' => filled($title) ? $title : self::titleFrom($filename),
                'type' => $attributes['type'],
                'is_core' => $attributes['is_core'],
                'language' => $attributes['language'],
                'effective_date' => $attributes['effective_date'] ?? null,
                'uploaded_by_user_id' => $source->user?->id,
            ]);

            return $this->storeVersion($document, $path, $filename, $sha256, $source);
        });
    }

    public function newVersion(Document $document, string $path, string $filename, IntakeSource $source): DocumentVersion
    {
        $sha256 = $this->hash($path);

        return $this->known($sha256, $source)
            ?? $this->transaction($sha256, $source, fn (): DocumentVersion => $this->storeVersion($document, $path, $filename, $sha256, $source));
    }

    /**
     * A file that was turned down, for a new judgement: the same version with
     * its file back, in a run of its own. The runs it had stay, so who turned
     * it down can still be seen.
     *
     * @return bool whether it was; someone else may have been first
     */
    public function takeInAgain(DocumentVersion $version, string $path, string $filename, IntakeSource $source): bool
    {
        $taken = false;

        $this->transaction($version->sha256, $source, function () use ($version, $path, $filename, $source, &$taken): DocumentVersion {
            DocumentVersion::query()->whereKey($version->id)->lockForUpdate()->first();
            $version->refresh();

            $this->addSource($version, $source, $filename);

            if (! $version->isRejected()) {
                return $version;
            }

            $version->update([
                // Newer than what came after it.
                'version_number' => DocumentVersion::query()->where('document_id', $version->document_id)->where('version_number', '>', $version->version_number)->exists()
                    ? $this->nextNumber($version->document)
                    : $version->version_number,
                'rejected_at' => null,
                'rejection_reason' => null,
                'placement' => null,
                'processed_at' => null,
            ]);
            $version->update(['disk' => (string) config('knowledge.disk'), 'path' => $this->storeFile($version->document, $version->version_number, $path, $version->sha256, $version->format())]);

            $this->runs->start($version, $source->trigger, $source->run, $source->by ?? $source->user);
            $version->document->touch();
            $taken = true;

            return $version;
        });

        return $taken;
    }

    /**
     * Remove a document, its versions and their files. Everything derived from
     * them goes with the database cascade, except its facts: a fact stated
     * elsewhere too stays, and one stated only here stays or goes as the
     * remover chose (FactSources::release).
     *
     * @return array{kept: int, removed: int}
     */
    public function delete(Document $document, bool $keepFacts): array
    {
        $directory = self::directory($document);
        $published = $document->current_version_id !== null;

        $result = DB::transaction(function () use ($document, $keepFacts): array {
            $result = $this->facts->release($document, $keepFacts);

            // What was done with it stays; what was underway, or waited for
            // someone, has nothing left to be about.
            $open = Run::query()
                ->whereIn('document_version_id', $document->versions()->select('id'))
                ->current()
                ->whereIn('status', [...RunStatus::active(), RunStatus::ActionRequired])
                ->get();

            foreach ($open as $run) {
                $this->ledger->cancel($run);
            }

            $document->delete();

            return $result;
        });

        Storage::disk((string) config('knowledge.disk'))->deleteDirectory($directory);

        if ($published) {
            RefreshKnowledgeProfile::dispatchOnCommit();
        }

        return $result;
    }

    /**
     * Add a source to a version that already exists: once per mail.
     */
    public function addSource(DocumentVersion $version, IntakeSource $source, string $filename): DocumentSource
    {
        $attributes = ['document_id' => $version->document_id, 'kind' => $source->kind, 'user_id' => $source->user?->id, 'filename' => $filename, 'context' => $source->context];

        return $source->email === null
            ? DocumentSource::create(['document_version_id' => $version->id, ...$attributes])
            : DocumentSource::query()->createOrFirst(['document_version_id' => $version->id, 'email_id' => $source->email->id], $attributes);
    }

    /**
     * "personeelshandboek_2026-v3.pdf" becomes "Personeelshandboek 2026 v3".
     */
    public static function titleFrom(string $filename): string
    {
        $name = pathinfo($filename, PATHINFO_FILENAME);

        return Str::of($name)->replace(['_', '-'], ' ')->squish()->ucfirst()->limit(255, '')->toString() ?: __('Untitled document');
    }

    /**
     * The version this file already is, if any. Null means: take it in.
     */
    private function known(string $sha256, IntakeSource $source): ?DocumentVersion
    {
        $existing = DocumentVersion::query()->with('document')->where('sha256', $sha256)->first();

        if ($existing === null) {
            return null;
        }

        if ($source->kind === SourceKind::Mail) {
            $this->addSource($existing, $source, $existing->original_filename);

            return $existing;
        }

        // Turned down before; uploading it on purpose is a new decision.
        if ($existing->isRejected()) {
            $document = $existing->document;
            $existing->delete();

            // A rejected version left no facts behind.
            if (! $document->versions()->exists()) {
                $this->delete($document, keepFacts: false);
            }

            return null;
        }

        throw ValidationException::withMessages([
            'file' => __('This file has already been uploaded as :title (version :version).', [
                'title' => $existing->document->title,
                'version' => $existing->version_number,
            ]),
        ]);
    }

    private function storeVersion(Document $document, string $path, string $filename, string $sha256, IntakeSource $source): DocumentVersion
    {
        $disk = (string) config('knowledge.disk');
        $number = $this->nextNumber($document);
        $format = DocumentFormat::detect($filename, mime_content_type($path) ?: null) ?? DocumentFormat::Pdf;
        $stored = $this->storeFile($document, $number, $path, $sha256, $format);

        $version = DocumentVersion::create([
            'document_id' => $document->id,
            'version_number' => $number,
            'original_filename' => Str::limit($filename, 255, ''),
            'mime_type' => $format->mimeType(),
            'size_bytes' => filesize($path) ?: 0,
            'disk' => $disk,
            'path' => $stored,
            'sha256' => $sha256,
            'uploaded_by_user_id' => $source->user?->id,
        ]);

        $this->addSource($version, $source, $filename);

        $this->runs->start($version, $source->trigger, $source->run, $source->by ?? $source->user);

        return $version;
    }

    private function nextNumber(Document $document): int
    {
        return (int) DocumentVersion::query()->where('document_id', $document->id)->max('version_number') + 1;
    }

    private function storeFile(Document $document, int $number, string $path, string $sha256, DocumentFormat $format): string
    {
        $stored = Storage::disk((string) config('knowledge.disk'))->putFileAs(
            self::directory($document)."/v{$number}",
            new File($path),
            "{$sha256}.{$format->extension()}",
        ) ?: throw new \RuntimeException('The file could not be stored.');

        return $this->written[] = $stored;
    }

    /**
     * Run the database work in a transaction; if it fails, remove the files it
     * already wrote so no orphan is left on the disk.
     *
     * @param  callable(): DocumentVersion  $work
     */
    private function transaction(string $sha256, IntakeSource $source, callable $work): DocumentVersion
    {
        $this->written = [];

        try {
            return DB::transaction(fn () => $work());
        } catch (UniqueConstraintViolationException $e) {
            // The same file, taken in at the same moment, won the race.
            $this->deleteWritten();

            return $this->known($sha256, $source) ?? throw $e;
        } catch (Throwable $e) {
            $this->deleteWritten();

            throw $e;
        }
    }

    private function deleteWritten(): void
    {
        Storage::disk((string) config('knowledge.disk'))->delete($this->written);
        $this->written = [];
    }

    private function hash(string $path): string
    {
        return hash_file('sha256', $path) ?: throw new \RuntimeException('The file could not be read.');
    }

    private static function directory(Document $document): string
    {
        return "accounts/{$document->account_id}/documents/{$document->id}";
    }
}
