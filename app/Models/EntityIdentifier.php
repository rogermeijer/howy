<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something an entity is recognised by. It says which entity is meant only
 * when exactly one holds it.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_id
 * @property EntityIdentifierKind $kind
 * @property string $value
 * @property string $normalized_value
 * @property EntityOrigin $origin
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Entity $entity
 * @property-read User|null $createdBy
 */
#[Fillable(['entity_id', 'kind', 'value', 'normalized_value', 'origin', 'created_by_user_id'])]
class EntityIdentifier extends Model
{
    use BelongsToAccount;

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => EntityIdentifierKind::class,
            'origin' => EntityOrigin::class,
        ];
    }
}
