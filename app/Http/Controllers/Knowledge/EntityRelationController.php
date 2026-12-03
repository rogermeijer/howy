<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\EntityOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\StoreEntityRelationRequest;
use App\Models\Entity;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Services\Knowledge\Entities\EntityLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * What an entity has to do with others. Added and removed from either side.
 */
class EntityRelationController extends Controller
{
    public function __construct(private readonly EntityLinks $links) {}

    public function store(StoreEntityRelationRequest $request, Entity $entity): RedirectResponse
    {
        $type = EntityRelationType::query()->findOrFail($request->integer('entity_relation_type_id'));
        $other = Entity::query()->findOrFail($request->integer('entity_id'));
        [$from, $to] = $request->boolean('inverse') ? [$other, $entity] : [$entity, $other];

        $fits = $from->id !== $to->id
            && ($type->from_entity_type_id === null || $type->from_entity_type_id === $from->entity_type_id)
            && ($type->to_entity_type_id === null || $type->to_entity_type_id === $to->entity_type_id);

        if (! $fits) {
            throw ValidationException::withMessages(['entity_id' => __('These two cannot relate like that.')]);
        }

        EntityRelation::query()->firstOrCreate(
            ['entity_relation_type_id' => $type->id, 'from_entity_id' => $from->id, 'to_entity_id' => $to->id],
            ['origin' => EntityOrigin::Manual],
        );

        $this->links->changed($from, $to);

        return back();
    }

    public function destroy(Entity $entity, EntityRelation $relation): RedirectResponse
    {
        if ($relation->from_entity_id !== $entity->id && $relation->to_entity_id !== $entity->id) {
            abort(404);
        }

        $relation->delete();
        $this->links->changed($relation->from, $relation->to);

        return back();
    }
}
