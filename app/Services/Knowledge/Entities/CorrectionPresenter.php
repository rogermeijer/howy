<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\CorrectionStatus;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use Illuminate\Support\Collection;

/**
 * A correction as its check page shows it: what goes where, and where it
 * contradicts what holds there, with Howy's suggestion and what was chosen.
 *
 * @phpstan-import-type Conflict from KnowledgeCorrection
 */
class CorrectionPresenter
{
    public function __construct(private readonly KnowledgeCorrections $corrections) {}

    /**
     * @return array<string, mixed>
     */
    public function page(KnowledgeCorrection $correction): array
    {
        $correction->loadMissing(['run', 'entity.type', 'toEntity.type', 'fact.document', 'document', 'createdBy', 'decidedBy']);
        $conflicts = $correction->conflicts ?? [];
        $facts = KnowledgeFact::query()
            ->with(['document', 'source', 'entityLinks.entity'])
            ->whereKey([...array_column($conflicts, 'fact'), ...array_filter(array_column($conflicts, 'known'))])
            ->get()
            ->keyBy('id');

        return [
            'runId' => $correction->run_id,
            'title' => $correction->run->title ?? null,
            'status' => $correction->status->value,
            'waits' => $correction->status === CorrectionStatus::Waiting,
            'judging' => $correction->status === CorrectionStatus::Judging,
            'answer' => $correction->answer->value,
            'what' => $correction->document !== null
                ? ['kind' => 'document', 'title' => $correction->document->title, 'documentId' => $correction->document->id]
                : ['kind' => 'fact', 'title' => (string) $correction->fact?->statement, 'documentId' => $correction->fact?->document_id],
            'from' => $this->entity($correction->entity),
            'to' => $this->entity($correction->toEntity),
            'facts' => count($correction->fact_ids ?? []),
            'by' => $correction->createdBy?->name,
            'at' => $correction->created_at?->toIso8601String(),
            'decidedBy' => $correction->decidedBy?->name,
            'decidedAt' => $correction->decided_at?->toIso8601String(),
            'conflicts' => array_map(fn (array $conflict): array => $this->conflict($conflict, $facts), $conflicts),
            'open' => count(array_filter($conflicts, fn (array $conflict): bool => KnowledgeCorrections::effective($conflict) === null)),
            'seen' => ['correction' => $this->corrections->fingerprint($correction)],
        ];
    }

    /**
     * What the list of what waits says of it, in the shape of a contribution.
     *
     * @return array<string, mixed>
     */
    public function row(KnowledgeCorrection $correction): array
    {
        $conflicts = $correction->conflicts ?? [];

        return [
            'runId' => $correction->run_id,
            'title' => $correction->run->title ?? null,
            'from' => null,
            'uploadedBy' => null,
            'by' => $correction->createdBy?->name,
            'at' => $correction->created_at?->toIso8601String(),
            'documents' => [],
            'statements' => 0,
            'facts' => count($correction->fact_ids ?? []),
            'conflicts' => count($conflicts),
            'open' => count(array_filter($conflicts, fn (array $conflict): bool => KnowledgeCorrections::effective($conflict) === null)),
            'processing' => $correction->status === CorrectionStatus::Judging ? 1 : 0,
            'requests' => 0,
            'find' => false,
            'correction' => true,
            'questions' => 0,
        ];
    }

    /**
     * @param  Conflict  $conflict
     * @param  Collection<int, KnowledgeFact>  $facts
     * @return array<string, mixed>
     */
    private function conflict(array $conflict, Collection $facts): array
    {
        $fact = $facts->get($conflict['fact']);
        $known = $conflict['known'] === null ? null : $facts->get($conflict['known']);

        return [
            'factId' => $conflict['fact'],
            'fact' => $fact === null ? null : $this->fact($fact),
            'known' => $known === null ? null : $this->fact($known),
            'explanation' => $conflict['explanation'],
            'suggestion' => match ($conflict['holds']) {
                'new' => 'move',
                'known' => 'keep',
                default => null,
            },
            'choice' => $conflict['choice'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fact(KnowledgeFact $fact): array
    {
        return [
            'id' => $fact->id,
            'statement' => $fact->statement,
            'status' => $fact->status->value,
            'about' => array_values($fact->entityLinks->map(fn (EntityLink $link): array => ['id' => $link->entity_id, 'name' => $link->entity->name])->all()),
            'from' => $fact->document->title ?? ($fact->source instanceof Email ? $fact->source->subject : null),
            'documentId' => $fact->document_id,
        ];
    }

    /**
     * @return array{id: int, name: string, type: string}|null
     */
    private function entity(?Entity $entity): ?array
    {
        return $entity === null ? null : ['id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type->name];
    }
}
