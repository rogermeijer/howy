<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\FactStatus;
use App\Models\EntityLink;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Statement;

/**
 * What a claim is about decides what it is held against. Without entities it
 * is about the whole organisation. Two claims bear on each other when both
 * are, or when they share an entity; a claim about an entity beside one about
 * the whole organisation is an exception, and both hold.
 *
 * A claim that waits is also about what its mentions count as now. One that is
 * new, or that nobody could place yet, is told apart by its mention, as a
 * negative id: it is the same only as itself.
 */
class EntityScope
{
    /** What has to be loaded to know it without a query each. */
    public const array LOADS = ['entityLinks.entity', 'mentionTargets.mention.entity'];

    /**
     * @return list<int>
     */
    public static function ids(KnowledgeFact|Statement $claim): array
    {
        return array_keys(self::names($claim));
    }

    /**
     * @return array<int, string> by entity id, or the mention's as a negative one
     */
    public static function names(KnowledgeFact|Statement $claim): array
    {
        $names = $claim->entityLinks
            ->mapWithKeys(fn (EntityLink $link): array => [$link->entity_id => $link->entity->name])
            ->all();

        // What counts already is not about what is only being asked.
        $waits = $claim instanceof Statement || $claim->status === FactStatus::Proposed;

        foreach ($waits ? $claim->mentionTargets : [] as $target) {
            /** @var EntityMentionTarget $target */
            $id = $target->mention->scopeId();

            if ($id !== null) {
                $names[$id] ??= $target->mention->name();
            }
        }

        ksort($names);

        return $names;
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
