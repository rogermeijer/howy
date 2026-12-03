<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use Database\Factories\EntityRelationTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * How two entities can relate, as the account defines it: "project of".
 *
 * @property int $id
 * @property int $account_id
 * @property string $name
 * @property string|null $inverse_name the same from the other side; null reads the same both ways
 * @property bool $shares_knowledge whether an answer about one may use what is known about the other
 * @property int|null $from_entity_type_id
 * @property int|null $to_entity_type_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read EntityType|null $fromType
 * @property-read EntityType|null $toType
 * @property-read Collection<int, EntityRelation> $relations
 */
#[Fillable(['name', 'inverse_name', 'shares_knowledge', 'from_entity_type_id', 'to_entity_type_id'])]
class EntityRelationType extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EntityRelationTypeFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'shares_knowledge' => false,
    ];

    /**
     * @return BelongsTo<EntityType, $this>
     */
    public function fromType(): BelongsTo
    {
        return $this->belongsTo(EntityType::class, 'from_entity_type_id');
    }

    /**
     * @return BelongsTo<EntityType, $this>
     */
    public function toType(): BelongsTo
    {
        return $this->belongsTo(EntityType::class, 'to_entity_type_id');
    }

    /**
     * @return HasMany<EntityRelation, $this>
     */
    public function relations(): HasMany
    {
        return $this->hasMany(EntityRelation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['shares_knowledge' => 'boolean'];
    }
}
