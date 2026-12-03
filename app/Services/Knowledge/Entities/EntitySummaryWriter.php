<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityStatus;
use App\Enums\FactStatus;
use App\Models\Document;
use App\Models\Entity;
use App\Models\EntityRelation;
use App\Models\KnowledgeFact;
use App\Services\Knowledge\Ai\Agents\EntitySummarizer;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rewrites the overviews of what the account keeps track of, where something
 * about it changed, from what is approved alone.
 */
class EntitySummaryWriter
{
    public function __construct(private readonly AiGateway $ai) {}

    public function refreshStale(): int
    {
        $refreshed = 0;

        foreach (Entity::query()->with('type')->where('summary_stale', true)->where('status', EntityStatus::Active)->orderBy('id')->get() as $entity) {
            try {
                $this->refresh($entity);
                $refreshed++;
            } catch (Throwable $e) {
                // It keeps the one it had, and stays stale; the others get theirs.
                report($e);
            }
        }

        return $refreshed;
    }

    private function refresh(Entity $entity): void
    {
        $material = $this->material($entity);

        $summary = $material === '' ? '' : trim((string) ($this->ai->structured(
            new EntitySummarizer,
            EntityPrompt::mask(KnowledgeLanguage::instruction()."\n{$entity->type->name}: {$entity->name}\n\n{$material}"),
            'entity_summary',
            $entity,
        )['summary'] ?? ''));

        $entity->update(['summary' => $summary !== '' ? $summary : null, 'summary_stale' => false]);
    }

    /**
     * Without a fact or a document there is nothing to say of it.
     */
    private function material(Entity $entity): string
    {
        $facts = KnowledgeFact::query()
            ->inScope([$entity->id])
            ->whereIn('status', FactStatus::live())
            ->orderByRaw('coalesce(valid_from, created_at::date) desc')
            ->orderByDesc('id')
            ->limit((int) config('knowledge.entities.summary_max_facts'))
            ->get()
            ->map(fn (KnowledgeFact $fact): string => '- '.($fact->valid_from ?? $fact->created_at)?->toDateString().': '.$fact->statement);

        $documents = Document::query()
            ->with('currentVersion.summary')
            ->whereNull('ignored_at')
            ->whereHas('currentVersion.entityLinks', fn (Builder $query) => $query->where('entity_id', $entity->id))
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Document $document): string => "- {$document->title}: ".Str::limit($document->currentVersion->summary->text ?? '–', 600));

        if ($facts->isEmpty() && $documents->isEmpty()) {
            return '';
        }

        $relations = [
            ...$entity->relations()->with(['type', 'to.type'])->get()->map(fn (EntityRelation $relation): string => "- {$relation->type->name} {$relation->to->name} ({$relation->to->type->name})")->all(),
            ...$entity->inverseRelations()->with(['type', 'from.type'])->get()->map(fn (EntityRelation $relation): string => '- '.($relation->type->inverse_name ?? $relation->type->name)." {$relation->from->name} ({$relation->from->type->name})")->all(),
        ];

        return implode("\n\n", array_filter([
            $entity->description === null ? null : "<description>\n{$entity->description}\n</description>",
            $relations === [] ? null : "<relations>\n".implode("\n", $relations)."\n</relations>",
            $facts->isEmpty() ? null : "<facts>\n".$facts->implode("\n")."\n</facts>",
            $documents->isEmpty() ? null : "<documents>\n".$documents->implode("\n")."\n</documents>",
        ]));
    }
}
