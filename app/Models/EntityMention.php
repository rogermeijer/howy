<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\MentionAnswer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A name in a mail or document that may be a client, a project or whatever
 * else the account keeps track of: what Howy makes of it, and what a person
 * said. The answer counts as soon as it is there; the links are made when the
 * contribution is approved. After that it is remembered, for the next time.
 *
 * @property int $id
 * @property int $account_id
 * @property int|null $run_id
 * @property int|null $entity_type_id null: an organisation of no kind the account keeps track of
 * @property string $mention as it was written
 * @property string $normalized_mention
 * @property string|null $context the sentence it was in
 * @property MentionAnswer|null $suggestion null: Howy has no idea
 * @property bool $certain
 * @property int|null $suggested_entity_id
 * @property list<int>|null $candidate_ids
 * @property string|null $new_name
 * @property list<string>|null $new_aliases
 * @property string|null $reason
 * @property MentionAnswer|null $resolution
 * @property int|null $chosen_entity_id
 * @property int|null $chosen_type_id
 * @property string|null $chosen_name
 * @property bool $remember as another name of what it turned out to be
 * @property int|null $resolved_by_user_id
 * @property Carbon|null $resolved_at
 * @property MentionAnswer|null $answer what counts now
 * @property int|null $entity_id the entity it counts as, once that exists
 * @property Carbon|null $judging_at
 * @property Carbon|null $settled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run|null $run
 * @property-read EntityType|null $type
 * @property-read EntityType|null $chosenType
 * @property-read Entity|null $entity
 * @property-read Entity|null $suggestedEntity
 * @property-read User|null $resolvedBy
 * @property-read Collection<int, EntityMentionTarget> $targets
 */
#[Fillable([
    'run_id', 'entity_type_id', 'mention', 'normalized_mention', 'context', 'suggestion', 'certain', 'suggested_entity_id',
    'candidate_ids', 'new_name', 'new_aliases', 'reason', 'resolution', 'chosen_entity_id', 'chosen_type_id', 'chosen_name',
    'remember', 'resolved_by_user_id', 'resolved_at', 'judging_at', 'settled_at',
])]
class EntityMention extends Model
{
    use BelongsToAccount;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'certain' => false,
        'remember' => false,
    ];

    /**
     * A person's answer goes before Howy's.
     */
    protected static function booted(): void
    {
        static::saving(function (EntityMention $mention): void {
            $answer = $mention->resolution ?? $mention->suggestion;

            $mention->forceFill([
                'answer' => $answer,
                'entity_id' => match (true) {
                    $answer?->isEntity() !== true => null,
                    $mention->resolution !== null => $mention->chosen_entity_id,
                    default => $mention->suggested_entity_id,
                },
            ]);
        });
    }

    /**
     * What claims that are about it are told apart by: its entity, or, as long
     * as there is none, itself. Null when it is about nothing in particular.
     */
    public function scopeId(): ?int
    {
        return match (true) {
            $this->entity_id !== null => $this->entity_id,
            $this->answer === null, $this->answer === MentionAnswer::New => -$this->id,
            default => null,
        };
    }

    /**
     * What it is called as it counts now.
     */
    public function name(): string
    {
        return match (true) {
            $this->entity !== null => $this->entity->name,
            $this->answer === MentionAnswer::New => $this->chosen_name ?? $this->new_name ?? $this->mention,
            default => $this->mention,
        };
    }

    /**
     * The kind it is, or would be.
     */
    public function kindId(): ?int
    {
        return $this->entity->entity_type_id ?? $this->chosen_type_id ?? $this->entity_type_id;
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /**
     * @return BelongsTo<EntityType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(EntityType::class, 'entity_type_id');
    }

    /**
     * @return BelongsTo<EntityType, $this>
     */
    public function chosenType(): BelongsTo
    {
        return $this->belongsTo(EntityType::class, 'chosen_type_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function suggestedEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'suggested_entity_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    /**
     * @return HasMany<EntityMentionTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(EntityMentionTarget::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'suggestion' => MentionAnswer::class,
            'resolution' => MentionAnswer::class,
            'answer' => MentionAnswer::class,
            'certain' => 'boolean',
            'remember' => 'boolean',
            'candidate_ids' => 'array',
            'new_aliases' => 'array',
            'resolved_at' => 'datetime',
            'judging_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }
}
