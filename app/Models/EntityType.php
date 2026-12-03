<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use Database\Factories\EntityTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A kind of thing knowledge can be about, as the account defines it: a client,
 * a project, a supplier.
 *
 * @property int $id
 * @property int $account_id
 * @property string $name
 * @property string|null $description what it is
 * @property string|null $identification how to spot it
 * @property bool $is_enabled recognised, or only kept
 * @property bool $ai_may_propose whether new ones are proposed
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Collection<int, Entity> $entities
 */
#[Fillable(['name', 'description', 'identification', 'is_enabled', 'ai_may_propose', 'sort_order'])]
class EntityType extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EntityTypeFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_enabled' => true,
        'ai_may_propose' => true,
        'sort_order' => 0,
    ];

    /**
     * @return HasMany<Entity, $this>
     */
    public function entities(): HasMany
    {
        return $this->hasMany(Entity::class);
    }

    /**
     * How it can relate to others, from either side.
     *
     * @return Builder<EntityRelationType>
     */
    public function relationTypes(): Builder
    {
        return EntityRelationType::query()->where(fn (Builder $query) => $query
            ->where('from_entity_type_id', $this->id)
            ->orWhere('to_entity_type_id', $this->id));
    }

    /**
     * Whether there are entities of it, or relations that go by it: then it
     * stays. A way to relate that nothing uses does not hold it.
     */
    public function isInUse(): bool
    {
        return $this->entities()->exists() || $this->relationTypes()->whereHas('relations')->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'ai_may_propose' => 'boolean',
        ];
    }
}
