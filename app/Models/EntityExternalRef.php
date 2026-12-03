<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What an entity is called in another system, a CRM say.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_id
 * @property string $provider
 * @property string $external_id
 * @property string|null $url
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Entity $entity
 */
#[Fillable(['entity_id', 'provider', 'external_id', 'url', 'synced_at'])]
class EntityExternalRef extends Model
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }
}
