<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\FactStatus;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Http\Resources\Knowledge\DocumentResource;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\EntityLink;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopicLink;
use App\Models\Run;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Knowledge\Entities\EntityAwareness;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Facts\FactSourcePresenter;
use App\Services\Knowledge\Review\VersionReviewPresenter;
use App\Services\Runs\RunPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "How is this stored": a document's section tree, and per section its chunks
 * with their context lines, its summary, facts and folders, plus a timeline
 * of how each version was processed.
 */
class DocumentInspectorController extends Controller
{
    public function __construct(
        private readonly FactSourcePresenter $sources,
        private readonly SectionEnrichment $enrichment,
        private readonly RunPresenter $presenter,
        private readonly VersionReviewPresenter $review,
        private readonly EntityLinks $entities,
    ) {}

    public function show(Request $request, Document $document): Response
    {
        $document->load(['currentVersion', 'latestVersion.currentRun.steps', 'uploadedBy', 'ignoredBy']);

        // The version on screen is the one that is live, unless a newer one
        // is in progress or waiting for approval.

        /** @var DocumentVersion|null $version */
        $version = $request->filled('version')
            ? $document->versions()->whereKey($request->integer('version'))->firstOrFail()
            : $document->latestVersion;

        $sections = $version === null ? collect() : DocumentSection::query()
            ->where('document_version_id', $version->id)
            ->withCount(['chunks', 'factSources as facts_count'])
            ->orderBy('ordinal')
            ->get();

        $selectedId = $request->integer('section') ?: $sections->first(fn (DocumentSection $section): bool => $section->chunks_count > 0)?->id;

        return Inertia::render('knowledge/documents/show', [
            'document' => (new DocumentResource($document))->resolve(),
            'versions' => $document->versions()->with('currentRun.steps')->get()->map(fn (DocumentVersion $item): array => [
                'id' => $item->id,
                'number' => $item->version_number,
                'filename' => $item->original_filename,
                'status' => $item->displayStatus()->value,
                'isApproved' => $item->isApproved(),
                'isCurrent' => $item->id === $document->current_version_id,
                'createdAt' => $item->created_at?->toIso8601String(),
                'isPdf' => $item->isPdf(),
                'isImage' => $item->format()->isImage(),
            ]),
            'version' => $version?->only(['id', 'version_number']),
            'sections' => $sections->map(fn (DocumentSection $section): array => [
                'id' => $section->id,
                'parentId' => $section->parent_id,
                'level' => $section->level,
                'heading' => $section->heading,
                'pageFrom' => $section->page_from,
                'pageTo' => $section->page_to,
                'change' => $section->change_type->value,
                'tokenCount' => $section->token_count,
                'chunksCount' => $section->chunks_count,
                'factsCount' => $section->facts_count,
            ]),
            'section' => fn () => $selectedId ? $this->section($sections->firstWhere('id', $selectedId)) : null,
            'runs' => fn () => $version === null ? [] : $this->runs($version),
            'entities' => fn () => $version === null ? [] : $this->entities->chips($version->entityLinks()->with('entity.type')->get()),
            // How many of its facts that count are about each of them: they go along when that changes.
            'entityFacts' => fn () => EntityLink::query()
                ->whereIn('knowledge_fact_id', KnowledgeFact::query()->where('document_id', $document->id)->whereIn('status', FactStatus::live())->select('id'))
                ->selectRaw('entity_id, count(*) as facts')
                ->groupBy('entity_id')
                ->pluck('facts', 'entity_id')
                ->map(fn (mixed $count): int => (int) $count)
                ->all(),
            'ignored' => $document->isIgnored() ? ['by' => $document->ignoredBy?->name, 'at' => $document->ignored_at?->toIso8601String()] : null,
            // Being held against what holds where it goes, or waiting for the check page.
            'correction' => fn () => $this->correction($document),
            'entityAwareness' => EntityAwareness::enabled(),
            'waiting' => fn () => $version === null ? null : $this->waiting($version),
            'canManage' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    /**
     * @return array{runId: int|null, waits: bool, restore: bool}|null
     */
    private function correction(Document $document): ?array
    {
        $correction = KnowledgeCorrection::query()
            ->where('document_id', $document->id)
            ->whereIn('status', [CorrectionStatus::Judging, CorrectionStatus::Waiting])
            ->latest('id')
            ->first();

        return $correction === null ? null : [
            'runId' => $correction->run_id,
            'waits' => $correction->status === CorrectionStatus::Waiting,
            // Put back, rather than about something else.
            'restore' => $correction->answer === CorrectionAnswer::Restore,
        ];
    }

    /**
     * Every time the version was processed, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function runs(DocumentVersion $version): array
    {
        return array_values($version->runs()
            ->with(RunPresenter::loads())
            ->reorder()
            ->latest('id')
            ->get()
            ->map(fn (Run $run): array => $this->presenter->run($run))
            ->all());
    }

    /**
     * It waits for approval: on the page of the mail or upload it came with.
     *
     * @return array{runId: int, subject: string|null, misfit: array<string, mixed>|null}|null
     */
    private function waiting(DocumentVersion $version): ?array
    {
        $run = $version->awaitsApproval() ? $version->currentRun : null;

        return $run === null ? null : [
            'runId' => $run->id,
            'subject' => $run->root?->email?->subject,
            'misfit' => $version->misfit(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function section(?DocumentSection $section): ?array
    {
        if ($section === null) {
            return null;
        }

        $section->load(['summary', 'chunks']);

        // What it states, also where the fact is cited from somewhere else.
        $facts = KnowledgeFact::query()
            ->with(['sources.version', 'sources.section', 'relatedFact.document', 'relatedFact.version', 'entityLinks.entity.type', 'ignoredBy'])
            ->whereHas('sources', fn ($query) => $query->where('section_id', $section->id))
            ->orderBy('id')
            ->get();

        // Repeats of what the section said before, carried over on approval.
        $repeats = $facts->contains('status', FactStatus::Proposed) && ! $section->version->isApproved()
            ? array_flip(array_map(fn (array $carried): int => $carried['proposed']->id, array_values($this->enrichment->carried($section->version))))
            : [];

        $topics = KnowledgeTopicLink::query()
            ->with('topic')
            ->where('linkable_type', 'document_section')
            ->where('linkable_id', $section->id)
            ->get();

        return [
            'id' => $section->id,
            'heading' => $section->heading,
            'headingPath' => $section->heading_path,
            'pageFrom' => $section->page_from,
            'pageTo' => $section->page_to,
            'change' => $section->change_type->value,
            'summary' => $section->summary?->text,
            'chunks' => $section->chunks->map(fn (KnowledgeChunk $chunk): array => [
                'id' => $chunk->id,
                'kind' => $chunk->kind->value,
                'content' => $chunk->content,
                'context' => $chunk->context,
                'pageFrom' => $chunk->page_from,
                'pageTo' => $chunk->page_to,
                'tokenCount' => $chunk->token_count,
                'embedded' => $chunk->embedding_model !== null,
                'isCurrent' => $chunk->is_current,
            ]),
            'facts' => $facts->map(fn (KnowledgeFact $fact): array => [
                'id' => $fact->id,
                'statement' => $fact->statement,
                'status' => $fact->status->value,
                'ignored' => $fact->isIgnored() ? ['by' => $fact->ignoredBy?->name, 'at' => $fact->ignored_at?->toIso8601String(), 'withDocument' => $fact->ignored_with_document] : null,
                // Waiting for approval, what counts is how it compares with what is known.
                'verdict' => $fact->status === FactStatus::Proposed ? (isset($repeats[$fact->id]) ? 'carried' : ($fact->review_verdict ?? 'unchecked')) : null,
                'known' => $fact->status === FactStatus::Proposed && $fact->relatedFact !== null ? $this->review->known($fact->relatedFact) : null,
                'explanation' => $fact->status === FactStatus::Proposed ? $this->review->readable($fact->review_explanation) : null,
                'validFrom' => $fact->valid_from?->toDateString(),
                'validUntil' => $fact->valid_until?->toDateString(),
                'pageFrom' => $fact->page_from,
                'sources' => $this->sources->present($fact),
                'entities' => $this->entities->chips($fact->entityLinks),
            ]),
            'topics' => $topics->map(fn (KnowledgeTopicLink $link): array => [
                'id' => $link->topic->id,
                'name' => $link->topic->name,
                'origin' => $link->origin->value,
            ]),
        ];
    }
}
