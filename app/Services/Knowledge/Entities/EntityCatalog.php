<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use App\Models\Answer;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityMention;
use App\Models\EntityRelation;
use App\Models\EntityType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one place that makes and changes entities, so a name always comes with
 * its identifier and nothing is lost when two turn out to be the same.
 */
class EntityCatalog
{
    public function __construct(private readonly EntityLinks $links) {}

    /**
     * @param  list<string>  $aliases
     */
    public function create(EntityType $type, string $name, ?string $description = null, array $aliases = [], EntityOrigin $origin = EntityOrigin::Manual, ?User $by = null): Entity
    {
        return DB::transaction(function () use ($type, $name, $description, $aliases, $origin, $by): Entity {
            $entity = Entity::create([
                'entity_type_id' => $type->id,
                'name' => trim($name),
                'normalized_name' => EntityNames::normalize($name),
                'description' => $description,
                'origin' => $origin,
            ]);

            $this->identify($entity, EntityIdentifierKind::Name, $entity->name, $origin, $by);

            foreach ($aliases as $alias) {
                $this->identify($entity, EntityIdentifierKind::Alias, $alias, $origin, $by);
            }

            return $entity;
        });
    }

    public function update(Entity $entity, string $name, ?string $description): void
    {
        DB::transaction(function () use ($entity, $name, $description): void {
            $entity->update([
                'name' => trim($name),
                'normalized_name' => EntityNames::normalize($name),
                'description' => $description,
                // What it is called and what it is are part of both.
                'embedding' => null,
                'summary_stale' => true,
            ]);

            $entity->identifiers()->where('kind', EntityIdentifierKind::Name)->update([
                'value' => $entity->name,
                'normalized_value' => $entity->normalized_name,
            ]);

            // It is its name now.
            $entity->identifiers()->where('kind', EntityIdentifierKind::Alias)->where('normalized_value', $entity->normalized_name)->delete();
        });
    }

    /**
     * Something it is recognised by from now on; saying it twice is once.
     */
    public function identify(Entity $entity, EntityIdentifierKind $kind, string $value, EntityOrigin $origin = EntityOrigin::Manual, ?User $by = null): EntityIdentifier
    {
        $normalized = EntityNames::identifier($kind, $value);

        return EntityIdentifier::query()->firstOrCreate(
            ['entity_id' => $entity->id, 'kind' => $kind, 'normalized_value' => $normalized],
            [
                // Domains and addresses as compared, names as written.
                'value' => in_array($kind, [EntityIdentifierKind::EmailDomain, EntityIdentifierKind::EmailAddress], true) ? $normalized : trim($value),
                'origin' => $origin,
                'created_by_user_id' => $by?->id,
            ],
        );
    }

    public function archive(Entity $entity): void
    {
        $entity->update(['status' => EntityStatus::Archived]);
    }

    public function restore(Entity $entity): void
    {
        $entity->update(['status' => EntityStatus::Active]);
    }

    /**
     * Two that turn out to be one: everything of the source goes to the
     * target, its name becomes another name, and the source is gone.
     */
    public function merge(Entity $source, Entity $target, ?User $by = null): void
    {
        DB::transaction(function () use ($source, $target, $by): void {
            foreach ($source->links()->get() as $link) {
                $there = EntityLink::query()
                    ->where('entity_id', $target->id)
                    ->where($link->only(['statement_id', 'knowledge_fact_id', 'document_version_id', 'email_id', 'knowledge_topic_id']))
                    ->exists();

                if (! $there) {
                    $link->update(['entity_id' => $target->id]);
                }
            }

            foreach ($source->identifiers()->get() as $identifier) {
                $kind = $identifier->kind === EntityIdentifierKind::Name ? EntityIdentifierKind::Alias : $identifier->kind;

                if ($kind === EntityIdentifierKind::Alias && $identifier->normalized_value === $target->normalized_name) {
                    continue;
                }

                $this->identify($target, $kind, $identifier->value, $identifier->origin, $by);
            }

            $source->externalRefs()->update(['entity_id' => $target->id]);

            foreach ([...$source->relations()->get(), ...$source->inverseRelations()->get()] as $relation) {
                $this->moveRelation($relation, $source, $target);
            }

            // What was asked about it was asked about this one.
            foreach (Answer::query()->whereJsonContains('entity_ids', $source->id)->get() as $answer) {
                $answer->update(['entity_ids' => array_values(array_unique(array_map(fn (int $id): int => $id === $source->id ? $target->id : $id, $answer->entity_ids ?? [])))]);
            }

            // And so was what people said of names.
            foreach (['suggested_entity_id', 'chosen_entity_id', 'entity_id'] as $column) {
                EntityMention::query()->where($column, $source->id)->update([$column => $target->id]);
            }

            $source->delete();
            $this->links->changed($target);
        });
    }

    private function moveRelation(EntityRelation $relation, Entity $source, Entity $target): void
    {
        $from = $relation->from_entity_id === $source->id ? $target->id : $relation->from_entity_id;
        $to = $relation->to_entity_id === $source->id ? $target->id : $relation->to_entity_id;

        $there = EntityRelation::query()
            ->where('entity_relation_type_id', $relation->entity_relation_type_id)
            ->where('from_entity_id', $from)
            ->where('to_entity_id', $to)
            ->exists();

        // What related the two to each other says nothing any more.
        if ($from !== $to && ! $there) {
            $relation->update(['from_entity_id' => $from, 'to_entity_id' => $to]);
        }
    }
}
