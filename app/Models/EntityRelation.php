<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\EntityOrigin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Two entities that have to do with each other: Mysteryland is a project of
 * Halte Live.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_relation_type_id
 * @property int $from_entity_id
 * @property int $to_entity_id
 * @property EntityOrigin $origin
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read EntityRelationType $type
 * @property-read Entity $from
 * @property-read Entity $to
 */
#[Fillable(['entity_relation_type_id', 'from_entity_id', 'to_entity_id', 'origin'])]
class EntityRelation extends Model
{
    use BelongsToAccount;

    /**
     * @return BelongsTo<EntityRelationType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(EntityRelationType::class, 'entity_relation_type_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'from_entity_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'to_entity_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['origin' => EntityOrigin::class];
    }
}
