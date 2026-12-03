<?php

namespace App\Services\Knowledge\Review;

use App\Enums\FactStatus;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Jobs\Knowledge\RefreshTopicSummaries;
use App\Models\Document;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\User;
use App\Services\Knowledge\Enrichment\TopicOrganizer;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Facts\FactSources;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What does not belong here is set aside, not removed: it stays where it was,
 * shown with who set it aside and when, but nothing of it is searched,
 * answered from, held against what comes in or summarised. It can be put back.
 *
 * Setting aside takes nothing away from what holds, so it needs no judging.
 * Putting back does (something may have come in meanwhile that it
 * contradicts): that goes through a correction, which calls restore here once
 * it is decided.
 */
class IgnoredKnowledge
{
    public function __construct(
        private readonly FactSources $sources,
        private readonly EntityLinks $links,
        private readonly TopicOrganizer $topics,
    ) {}

    public function ignoreFact(KnowledgeFact $fact, User $by): void
    {
        DB::transaction(function () use ($fact, $by): void {
            $fact = KnowledgeFact::query()->whereKey($fact->id)->lockForUpdate()->firstOrFail();

            if (! in_array($fact->status, FactStatus::live(), true)) {
                throw new InvalidArgumentException('Only a fact that counts can be ignored.');
            }

            $this->setAside(collect([$fact]), $by, withDocument: false);
        });
    }

    /**
     * The document as a whole: its passages leave search, and the facts it
     * alone states go with it. A fact stated elsewhere too still holds from
     * there.
     */
    public function ignoreDocument(Document $document, User $by): void
    {
        DB::transaction(function () use ($document, $by): void {
            $document = Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if ($document->isIgnored()) {
                return;
            }

            $document->update(['ignored_at' => now(), 'ignored_by_user_id' => $by->id]);

            KnowledgeChunk::query()->where('document_id', $document->id)->where('source_type', 'document_version')->update(['is_current' => false]);

            $this->setAside(collect($this->sources->onlyIn($document)), $by, withDocument: true);
            $this->staleDocument($document);
        });
    }

    /**
     * Back as they were, once that is decided.
     *
     * @param  Collection<int, KnowledgeFact>  $facts
     */
    public function restoreFacts(Collection $facts): void
    {
        foreach ($facts as $fact) {
            if ($fact->status !== FactStatus::Ignored) {
                continue;
            }

            $fact->update([
                'status' => FactStatus::tryFrom((string) $fact->ignored_from) ?? ($fact->document?->is_core === true ? FactStatus::Core : FactStatus::Supplementary),
                'ignored_at' => null,
                'ignored_by_user_id' => null,
                'ignored_with_document' => false,
                'ignored_from' => null,
            ]);
        }

        $this->stale($facts);
    }

    /**
     * The document counts again: its passages are searched again. Its facts
     * come back through restoreFacts(), those it took along and nobody
     * decided otherwise of.
     */
    public function restoreDocument(Document $document): void
    {
        $document->update(['ignored_at' => null, 'ignored_by_user_id' => null]);
        $document->currentVersion?->makeCurrent();

        $this->staleDocument($document);
    }

    /**
     * What a document set aside took along, to come back with it.
     *
     * @return Collection<int, KnowledgeFact>
     */
    public function takenAlong(Document $document): Collection
    {
        return KnowledgeFact::query()
            ->where('document_id', $document->id)
            ->where('status', FactStatus::Ignored)
            ->where('ignored_with_document', true)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, KnowledgeFact>  $facts
     */
    private function setAside(Collection $facts, User $by, bool $withDocument): void
    {
        foreach ($facts as $fact) {
            $fact->update([
                'status' => FactStatus::Ignored,
                'ignored_at' => now(),
                'ignored_by_user_id' => $by->id,
                'ignored_with_document' => $withDocument,
                'ignored_from' => $fact->status->value,
            ]);
        }

        $this->stale($facts);
    }

    /**
     * What was summed up from them is written again: folders, the clients
     * and projects they are about, and the knowledge base at a glance.
     *
     * @param  Collection<int, KnowledgeFact>  $facts
     */
    private function stale(Collection $facts): void
    {
        if ($facts->isEmpty()) {
            return;
        }

        $ids = $facts->map(fn (KnowledgeFact $fact): int => $fact->id)->all();

        $topicIds = KnowledgeTopicLink::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('linkable_type', 'knowledge_fact')->whereIn('linkable_id', $ids))
                ->orWhere(fn ($query) => $query->where('linkable_type', 'document_section')->whereIn('linkable_id', $facts->pluck('section_id')->filter()->unique()->values())))
            ->pluck('topic_id')
            ->unique();

        $this->staleTopics($topicIds);
        $this->staleEntities(EntityLink::query()->whereIn('knowledge_fact_id', $ids)->pluck('entity_id'));
    }

    private function staleDocument(Document $document): void
    {
        $version = $document->currentVersion;

        if ($version === null) {
            return;
        }

        $this->staleTopics(KnowledgeTopicLink::query()
            ->where('linkable_type', 'document_section')
            ->whereIn('linkable_id', $version->sections()->select('id'))
            ->pluck('topic_id')
            ->unique());

        $this->staleEntities(EntityLink::query()->where('document_version_id', $version->id)->pluck('entity_id'));

        RefreshKnowledgeProfile::dispatchOnCommit();
    }

    /**
     * @param  Collection<array-key, mixed>  $topicIds
     */
    private function staleTopics(Collection $topicIds): void
    {
        foreach (KnowledgeTopic::query()->whereKey($topicIds)->get() as $topic) {
            $this->topics->markStale($topic);
        }

        if ($topicIds->isNotEmpty()) {
            RefreshTopicSummaries::dispatchOnCommit();
        }
    }

    /**
     * @param  Collection<array-key, mixed>  $entityIds
     */
    private function staleEntities(Collection $entityIds): void
    {
        $entities = Entity::query()->whereKey($entityIds->unique()->values())->get();

        if ($entities->isNotEmpty()) {
            $this->links->changed(...$entities->all());
        }
    }
}
