<?php

namespace App\Services\Knowledge\Entities;

use App\Models\EntityLink;
use App\Models\KnowledgeFact;
use App\Models\Statement;

/**
 * What a claim is about decides what it is held against. Without entities it
 * is about the whole organisation. Two claims bear on each other when both
 * are, or when they share an entity; a claim about an entity beside one about
 * the whole organisation is an exception, and both hold.
 */
class EntityScope
{
    /**
     * @return list<int>
     */
    public static function ids(KnowledgeFact|Statement $claim): array
    {
        return array_values($claim->entityLinks->map(fn (EntityLink $link): int => $link->entity_id)->unique()->sort()->all());
    }

    /**
     * @return array<int, string> by entity id
     */
    public static function names(KnowledgeFact|Statement $claim): array
    {
        return $claim->entityLinks
            ->sortBy('entity_id')
            ->mapWithKeys(fn (EntityLink $link): array => [$link->entity_id => $link->entity->name])
            ->all();
    }

    /**
     * They can be the same, or contradict each other.
     */
    public static function same(KnowledgeFact|Statement $claim, KnowledgeFact|Statement $other): bool
    {
        return self::bears(self::ids($claim), self::ids($other));
    }

    /**
     * The one is about an entity, the other the rule it may differ from.
     */
    public static function excepts(KnowledgeFact|Statement $claim, KnowledgeFact|Statement $rule): bool
    {
        return self::ids($claim) !== [] && self::ids($rule) === [];
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $others
     */
    public static function bears(array $ids, array $others): bool
    {
        return ($ids === [] && $others === []) || array_intersect($ids, $others) !== [];
    }
}
