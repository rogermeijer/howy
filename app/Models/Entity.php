<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use Database\Factories\EntityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One thing knowledge can be about: a client, a project. It exists once
 * someone, or an integration, said so.
 *
 * Knowledge is linked through EntityLink. Never attach(): a pivot skips the
 * tenancy trait and has no account_id.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_type_id
 * @property string $name
 * @property string $normalized_name
 * @property string|null $description
 * @property EntityStatus $status
 * @property EntityOrigin $origin
 * @property string|null $summary
 * @property bool $summary_stale
 * @property list<float>|null $embedding
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read EntityType $type
 * @property-read Collection<int, EntityIdentifier> $identifiers
 * @property-read Collection<int, EntityExternalRef> $externalRefs
 * @property-read Collection<int, EntityLink> $links
 * @property-read Collection<int, EntityRelation> $relations
 * @property-read Collection<int, EntityRelation> $inverseRelations
 */
#[Fillable(['entity_type_id', 'name', 'normalized_name', 'description', 'status', 'origin', 'summary', 'summary_stale', 'embedding'])]
#[Hidden(['embedding'])]
class Entity extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EntityFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'summary_stale' => false,
    ];

    /**
     * @return BelongsTo<EntityType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(EntityType::class, 'entity_type_id');
    }

    /**
     * @return HasMany<EntityIdentifier, $this>
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(EntityIdentifier::class)->orderBy('id');
    }

    /**
     * @return HasMany<EntityExternalRef, $this>
     */
    public function externalRefs(): HasMany
    {
        return $this->hasMany(EntityExternalRef::class)->orderBy('provider');
    }

    /**
     * @return HasMany<EntityLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(EntityLink::class);
    }

    /**
     * @return HasMany<EntityRelation, $this>
     */
    public function relations(): HasMany
    {
        return $this->hasMany(EntityRelation::class, 'from_entity_id');
    }

    /**
     * @return HasMany<EntityRelation, $this>
     */
    public function inverseRelations(): HasMany
    {
        return $this->hasMany(EntityRelation::class, 'to_entity_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EntityStatus::class,
            'origin' => EntityOrigin::class,
            'summary_stale' => 'boolean',
            'embedding' => AsVector::class,
        ];
    }
}
