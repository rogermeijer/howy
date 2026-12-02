<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Services\Knowledge\Review\ApprovalQueue;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Runs\RunError;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The one place where an administrator approves what reaches the knowledge
 * base: processed documents, uploaded or mailed, and the statements mail
 * would add or change. What one mail brought is listed together. A document
 * is judged on its own page, where its changes and conflicts are; a statement
 * is decided right here.
 */
class ApprovalController extends Controller
{
    public function index(ApprovalQueue $queue, InterpretationPresenter $presenter): Response
    {
        $documents = $queue->documents()
            ->with(['documentVersion.document.currentVersion', 'documentVersion.sources.user', 'documentVersion.sources.email', 'root.email', 'root.reading'])
            ->get();

        $mails = $queue->mails()->with(['email', 'parent.reading'])->get();

        // What a version looks like, to say so next to it.
        $alike = Document::query()
            ->whereKey($documents->map(fn (Run $run): ?int => $run->documentVersion->placement['document_id'] ?? null)->filter()->unique()->values())
            ->pluck('title', 'id');

        $groups = $documents->toBase()->merge($mails->toBase())
            ->groupBy(fn (Run $run): int => $run->rootKey())
            ->map(fn (Collection $runs): array => $this->group($runs, $alike, $presenter))
            ->sortByDesc('at')
            ->values()
            ->all();

        return Inertia::render('knowledge/approvals', ['groups' => $groups]);
    }

    /**
     * What one mail or upload set off that waits.
     *
     * @param  Collection<int, Run>  $runs
     * @param  Collection<int, string>  $alike
     * @return array<string, mixed>
     */
    private function group(Collection $runs, Collection $alike, InterpretationPresenter $presenter): array
    {
        $texts = $runs->filter(fn (Run $run): bool => $run->learnsFromText());
        $first = $runs->first();
        $email = $texts->first()->email ?? $first?->root?->email;
        $reading = $texts->first()?->parent->reading ?? $first?->root?->reading;

        return [
            'id' => $first?->rootKey(),
            'at' => ($email->received_at ?? $runs->max('worked_at'))?->toIso8601String(),
            'mail' => $email === null ? null : [
                'emailId' => $email->id,
                'subject' => $email->subject,
                'from' => $email->from_name ?? $email->from_email,
                'receivedAt' => $email->received_at?->toIso8601String(),
                'summary' => $reading?->summary,
            ],
            'documents' => $runs
                ->map(fn (Run $run): ?array => $run->documentVersion === null ? null : $this->document($run, $run->documentVersion, $alike))
                ->filter()
                ->values()
                ->all(),
            // Waiting to be approved, or a sender's request about one waiting to be dealt with.
            'statements' => $texts
                ->flatMap(fn (Run $run): array => $presenter->statements($run))
                ->filter(fn (array $statement): bool => $statement['review'] === 'pending'
                    || ($statement['senderRequest'] !== null && ! $statement['senderRequest']['handled']))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, string>  $alike
     * @return array<string, mixed>
     */
    private function document(Run $run, DocumentVersion $version, Collection $alike): array
    {
        return [
            'documentId' => $version->document_id,
            'versionId' => $version->id,
            'title' => $version->document->title,
            'filename' => $version->original_filename,
            'versionNumber' => $version->version_number,
            'replaces' => $version->document->currentVersion?->version_number,
            'hint' => in_array($version->placement['kind'] ?? null, ['similar', 'same_content'], true) ? [
                'kind' => $version->placement['kind'] ?? null,
                'title' => $alike[$version->placement['document_id'] ?? 0] ?? null,
            ] : null,
            'misfit' => $version->misfit(),
            'sources' => $version->sources->map(fn (DocumentSource $source): array => [
                'kind' => $source->kind->value,
                'user' => $source->user?->name,
                'emailId' => $source->email_id,
                'subject' => $source->email?->subject,
                'from' => $source->email === null ? null : ($source->email->from_name ?? $source->email->from_email),
            ])->values()->all(),
            'error' => RunError::shown($run->error),
            'processedAt' => ($version->processed_at ?? $version->updated_at)?->toIso8601String(),
        ];
    }
}
