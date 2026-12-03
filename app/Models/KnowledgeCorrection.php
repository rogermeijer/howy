<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a person said knowledge is not about, or that it does not belong here,
 * or that it counts again: about exactly one of a fact, a document or a mail.
 *
 * It is the answer Howy goes by from then on (what it is not about is not
 * linked again), and, while knowledge moves somewhere new, the question: it
 * counts there only once it is held against what holds there, and a person
 * decided where it contradicts something.
 *
 * @phpstan-type Conflict array{fact: int, known: int|null, explanation: string|null, holds: 'new'|'known'|null, choice: 'move'|'keep'|'ignore'|null}
 *
 * @property int $id
 * @property int $account_id
 * @property int|null $entity_id what it is not about
 * @property int|null $knowledge_fact_id
 * @property int|null $document_id
 * @property int|null $email_id
 * @property CorrectionAnswer $answer
 * @property int|null $to_entity_id
 * @property bool $with_facts a document's facts about it go along
 * @property CorrectionStatus $status
 * @property list<int>|null $fact_ids the facts that go somewhere new
 * @property list<Conflict>|null $conflicts what they contradict there, and what a person chose
 * @property int|null $run_id
 * @property int|null $created_by_user_id
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Entity|null $entity
 * @property-read Entity|null $toEntity
 * @property-read KnowledgeFact|null $fact
 * @property-read Document|null $document
 * @property-read Email|null $email
 * @property-read Run|null $run
 * @property-read User|null $createdBy
 * @property-read User|null $decidedBy
 */
#[Fillable([
    'entity_id', 'knowledge_fact_id', 'document_id', 'email_id', 'answer', 'to_entity_id', 'with_facts', 'status',
    'fact_ids', 'conflicts', 'run_id', 'created_by_user_id', 'decided_by_user_id', 'decided_at',
])]
class KnowledgeCorrection extends Model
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
     * @return BelongsTo<Entity, $this>
     */
    public function toEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'to_entity_id');
    }

    /**
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function fact(): BelongsTo
    {
        return $this->belongsTo(KnowledgeFact::class, 'knowledge_fact_id');
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<Email, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answer' => CorrectionAnswer::class,
            'status' => CorrectionStatus::class,
            'with_facts' => 'boolean',
            'fact_ids' => 'array',
            'conflicts' => 'array',
            'decided_at' => 'datetime',
        ];
    }
}
