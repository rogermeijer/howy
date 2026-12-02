<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AccountTopic;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Events\AccountChanged;
use Database\Factories\StatementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One claim a run took from a text, held against what the knowledge base
 * knows: new, known already, or contradicting it. What would change the
 * knowledge base waits for a person.
 *
 * @property int $id
 * @property int $account_id
 * @property int $run_id
 * @property int $position
 * @property string $statement
 * @property string $content_hash
 * @property string|null $subject
 * @property Carbon|null $valid_from
 * @property string|null $flag why someone should look twice
 * @property bool $from_history
 * @property StatementVerdict|null $verdict
 * @property int|null $fact_id
 * @property int|null $existing_fact_id
 * @property string|null $existing_statement
 * @property string|null $explanation
 * @property 'new'|'known'|null $holds which side of a conflict Howy thinks holds
 * @property string|null $choice what a person chose while it waits: new or keep for a conflict, else add or omit
 * @property StatementReviewStatus|null $review
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property bool $by_sender taken back by whoever sent it
 * @property 'withdraw'|'correct'|null $sender_choice
 * @property string|null $sender_correction
 * @property Carbon|null $sender_requested_at
 * @property Carbon|null $sender_handled_at
 * @property int|null $replaced_by_id
 * @property int|null $corrects_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run $run
 * @property-read KnowledgeFact|null $fact
 * @property-read KnowledgeFact|null $existingFact
 * @property-read User|null $reviewer
 * @property-read Statement|null $replacedBy
 * @property-read Statement|null $corrects
 * @property-read Collection<int, EntityLink> $entityLinks
 * @property-read Collection<int, EntityMentionTarget> $mentionTargets
 */
#[Fillable([
    'run_id', 'position', 'statement', 'content_hash', 'subject', 'valid_from', 'flag', 'from_history', 'verdict',
    'fact_id', 'existing_fact_id', 'existing_statement', 'explanation', 'holds', 'choice', 'review', 'reviewed_by_user_id', 'reviewed_at',
    'by_sender', 'sender_choice', 'sender_correction', 'sender_requested_at', 'sender_handled_at', 'replaced_by_id', 'corrects_id',
])]
class Statement extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<StatementFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'from_history' => false,
        'by_sender' => false,
    ];

    protected static function booted(): void
    {
        static::saved(function (Statement $statement): void {
            if ($statement->wasRecentlyCreated || $statement->wasChanged(['verdict', 'review', 'sender_requested_at', 'sender_handled_at', 'replaced_by_id'])) {
                AccountChanged::dispatch($statement->account_id, AccountTopic::Runs);
            }

            // A list of them open on the approvals page follows each decision.
            if ($statement->wasChanged(['review', 'sender_requested_at', 'sender_handled_at'])) {
                AccountChanged::dispatch($statement->account_id, AccountTopic::Approvals);
            }
        });
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /**
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function fact(): BelongsTo
    {
        return $this->belongsTo(KnowledgeFact::class, 'fact_id');
    }

    /**
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function existingFact(): BelongsTo
    {
        return $this->belongsTo(KnowledgeFact::class, 'existing_fact_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return BelongsTo<Statement, $this>
     */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    /**
     * The earlier statement of the thread this one corrects.
     *
     * @return BelongsTo<Statement, $this>
     */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_id');
    }

    public function isPending(): bool
    {
        return $this->review === StatementReviewStatus::Pending;
    }

    /**
     * The sender asked to change something about it, and nobody has yet.
     */
    public function hasOpenRequest(): bool
    {
        return $this->sender_requested_at !== null && $this->sender_handled_at === null;
    }

    /**
     * What it is about.
     *
     * @return HasMany<EntityLink, $this>
     */
    public function entityLinks(): HasMany
    {
        return $this->hasMany(EntityLink::class);
    }

    /**
     * What it is about as long as it waits.
     *
     * @return HasMany<EntityMentionTarget, $this>
     */
    public function mentionTargets(): HasMany
    {
        return $this->hasMany(EntityMentionTarget::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'from_history' => 'boolean',
            'verdict' => StatementVerdict::class,
            'review' => StatementReviewStatus::class,
            'reviewed_at' => 'datetime',
            'by_sender' => 'boolean',
            'sender_requested_at' => 'datetime',
            'sender_handled_at' => 'datetime',
        ];
    }
}
