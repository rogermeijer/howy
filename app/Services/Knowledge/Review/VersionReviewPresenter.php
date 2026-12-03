<?php

namespace App\Services\Knowledge\Review;

use App\Enums\FactStatus;
use App\Enums\SectionChange;
use App\Enums\TopicReview;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Knowledge\Facts\FactSourcePresenter;
use App\Services\Runs\RunError;

/**
 * What approving a version would change besides the facts it adds: what it
 * replaces, which sections differ, what expires, carries on and stays. And how
 * a fact it was held against is shown.
 */
class VersionReviewPresenter
{
    public function __construct(
        private readonly FactSourcePresenter $sources,
        private readonly SectionEnrichment $enrichment,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(DocumentVersion $version): array
    {
        $document = $version->document;
        $previous = $version->previous();
        $sections = DocumentSection::query()->where('document_version_id', $version->id)->get();
        $matched = $sections->pluck('previous_section_id')->filter()->unique()->count();

        $topics = KnowledgeTopic::query()
            ->whereIn('id', KnowledgeTopicLink::query()
                ->select('topic_id')
                ->where('linkable_type', 'document_section')
                ->whereIn('linkable_id', $sections->pluck('id')))
            ->orderBy('name')
            ->get();

        $sources = DocumentSource::query()->with(['user', 'email'])->where('document_version_id', $version->id)->orderBy('id')->get();

        // What approving does to the facts of the version this one follows.
        $plan = $this->enrichment->handOverPlan($version);
        $repeats = array_map(fn (array $carry): int => $carry['proposed']->id, $plan['carry'] ?? []);
        $expiring = $plan === null ? [] : $this->expiring($plan['expire'], $version, $repeats);
        $staying = $plan === null ? [] : array_values(array_map(fn (array $keep): array => [
            'id' => $keep['fact']->id,
            'statement' => $keep['fact']->statement,
            'source' => $this->sources->one($keep['source']->loadMissing(['version', 'section'])),
        ], array_filter($plan['keep'], fn (array $keep): bool => $keep['elsewhere'])));

        return [
            'versionId' => $version->id,
            'documentId' => $document->id,
            'title' => $document->title,
            'filename' => $version->original_filename,
            'versionNumber' => $version->version_number,
            'replaces' => $previous === null || $previous->id !== $document->current_version_id ? null : $previous->version_number,
            'previousVersionId' => $previous?->id,
            // Nothing to compare with: every section is simply there.
            'firstVersion' => $previous === null,
            'uploadedBy' => $version->uploadedBy?->name,
            // Every upload and every mail thread that brought this file.
            'sources' => $sources->map(fn (DocumentSource $source): array => [
                'kind' => $source->kind->value,
                'filename' => $source->filename,
                'user' => $source->user?->name,
                'emailId' => $source->email_id,
                'subject' => $source->email?->subject,
                'from' => $source->email === null ? null : ($source->email->from_name ?? $source->email->from_email),
                'context' => $source->context,
                'createdAt' => $source->created_at?->toIso8601String(),
            ])->values()->all(),
            'summary' => $version->summary?->text,
            'error' => RunError::shown($version->currentRun?->error),
            'sections' => [
                'unchanged' => $sections->where('change_type', SectionChange::Unchanged)->count(),
                'changed' => $sections->where('change_type', SectionChange::Changed)->count(),
                'added' => $sections->where('change_type', SectionChange::Added)->count(),
                'removed' => $previous === null ? 0 : max(0, DocumentSection::query()->where('document_version_id', $previous->id)->count() - $matched),
            ],
            'placement' => $this->placement($version),
            // Why it may not belong in this knowledge base.
            'misfit' => $version->misfit(),
            // What goes on approval, and what stays because something else says it too.
            'expiring' => $expiring,
            'staying' => $staying,
            // Said word for word again in a changed section: carries on as it is.
            'carried' => array_map(fn (array $carry): array => [
                'id' => $carry['fact']->id,
                'statement' => $carry['fact']->statement,
                'sectionId' => $carry['to']->id,
                'heading' => $carry['to']->heading_path,
            ], $plan['carry'] ?? []),
            'folders' => $topics->map(fn (KnowledgeTopic $topic): array => [
                'id' => $topic->id,
                'name' => $topic->name,
                'isNew' => $topic->review_status === TopicReview::New,
            ])->values()->all(),
        ];
    }

    /**
     * A known fact and where it comes from.
     *
     * @return array<string, mixed>
     */
    public function known(KnowledgeFact $known): array
    {
        $email = $known->source_type === 'email' ? Email::query()->whereKey($known->source_id)->first(['id', 'subject']) : null;

        return [
            'statement' => $known->statement,
            'status' => $known->status->value,
            'source' => $email !== null
                ? ['type' => 'email', 'id' => $email->id, 'title' => (string) $email->subject]
                : ['type' => 'document', 'id' => $known->document_id, 'title' => $known->documentTitle(), 'versionNumber' => $known->version?->version_number],
        ];
    }

    /**
     * Explanations written before the check stopped naming facts by id read
     * "fact 182 says": say "the known fact" instead.
     */
    public function readable(?string $explanation): ?string
    {
        return $explanation === null ? null : (string) preg_replace('/\b(?:fact|feit)\s+#?\d+\b/iu', __('the known fact'), $explanation);
    }

    /**
     * The facts of the previous version that expire on approval, in the order
     * of that version: whether their section is gone or changed, and the new
     * fact that takes their place (the same words, else the same subject in
     * the section it became).
     *
     * @param  list<KnowledgeFact>  $facts
     * @param  list<int>  $repeats  facts of this version that carry an old one on, not new
     * @return list<array{id: int, statement: string, sectionId: int|null, heading: string|null, sectionRemoved: bool, replacedBy: string|null}>
     */
    private function expiring(array $facts, DocumentVersion $version, array $repeats): array
    {
        $sections = DocumentSection::query()->whereKey(array_values(array_unique(array_filter(array_map(fn (KnowledgeFact $fact): ?int => $fact->section_id, $facts)))))->get()->keyBy('id');
        $became = DocumentSection::query()->where('document_version_id', $version->id)->whereNotNull('previous_section_id')->pluck('id', 'previous_section_id');
        $proposed = KnowledgeFact::query()->where('document_version_id', $version->id)->where('status', FactStatus::Proposed)->whereKeyNot($repeats)->get(['id', 'statement', 'subject', 'section_id', 'content_hash']);

        return array_values(collect($facts)
            ->sortBy(fn (KnowledgeFact $fact): array => [$sections->get((int) $fact->section_id)->ordinal ?? PHP_INT_MAX, $fact->id])
            ->map(function (KnowledgeFact $fact) use ($sections, $became, $proposed): array {
                $now = $became[(int) $fact->section_id] ?? null;
                $there = $proposed->where('section_id', $now);
                $replacement = $now === null ? null : ($there->firstWhere('content_hash', $fact->content_hash)
                    ?? ($fact->subject === null ? null : $there->firstWhere('subject', $fact->subject)));

                return [
                    'id' => $fact->id,
                    'statement' => $fact->statement,
                    'sectionId' => $fact->section_id,
                    'heading' => $sections->get((int) $fact->section_id)?->heading_path,
                    'sectionRemoved' => $now === null,
                    'replacedBy' => $replacement?->statement,
                ];
            })
            ->all());
    }

    /**
     * Where the version was put and why, with the document it points at.
     *
     * @return array<string, mixed>|null
     */
    private function placement(DocumentVersion $version): ?array
    {
        $placement = $version->placement;

        if ($placement === null || $placement['kind'] === 'new') {
            return $placement;
        }

        $documentId = $placement['document_id'] ?? null;

        return [
            ...$placement,
            'title' => $documentId === null ? null : Document::query()->whereKey($documentId)->value('title'),
        ];
    }
}
