<?php

namespace App\Services\Knowledge\Entities;

use App\Models\EntityRelation;
use Illuminate\Database\Eloquent\Builder;

/**
 * What entities have to do with each other, as far as it matters for what is
 * known about them.
 */
class EntityRelations
{
    /**
     * The entities one sharing relation away, whichever side it is read from.
     * No further: what a client's other project knows is not this one's.
     *
     * @param  list<int>  $entityIds
     * @return list<int> without those asked about
     */
    public function sharing(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        $relations = EntityRelation::query()
            ->whereHas('type', fn (Builder $query) => $query->where('shares_knowledge', true))
            ->where(fn (Builder $query) => $query->whereIn('from_entity_id', $entityIds)->orWhereIn('to_entity_id', $entityIds))
            ->get(['id', 'from_entity_id', 'to_entity_id']);

        return array_values($relations
            ->flatMap(fn (EntityRelation $relation): array => [$relation->from_entity_id, $relation->to_entity_id])
            ->unique()
            ->diff($entityIds)
            ->sort()
            ->all());
    }
}
