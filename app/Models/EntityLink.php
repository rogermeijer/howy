<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\EntityOrigin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something that is about an entity: exactly one of a statement, a fact, a
 * document version, an email or a folder. What has no link is about the whole
 * organisation.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_id
 * @property int|null $statement_id
 * @property int|null $knowledge_fact_id
 * @property int|null $document_version_id
 * @property int|null $email_id
 * @property int|null $knowledge_topic_id
 * @property EntityOrigin $origin
 * @property float|null $confidence
 * @property int|null $run_id the run that found it, to take it back
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Entity $entity
 * @property-read Statement|null $statement
 * @property-read KnowledgeFact|null $fact
 * @property-read DocumentVersion|null $documentVersion
 * @property-read Email|null $email
 * @property-read KnowledgeTopic|null $topic
 */
#[Fillable(['entity_id', 'statement_id', 'knowledge_fact_id', 'document_version_id', 'email_id', 'knowledge_topic_id', 'origin', 'confidence', 'run_id', 'created_by_user_id'])]
class EntityLink extends Model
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
     * @return BelongsTo<Statement, $this>
     */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }

    /**
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function fact(): BelongsTo
    {
        return $this->belongsTo(KnowledgeFact::class, 'knowledge_fact_id');
    }

    /**
     * @return BelongsTo<DocumentVersion, $this>
     */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }

    /**
     * @return BelongsTo<Email, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }

    /**
     * @return BelongsTo<KnowledgeTopic, $this>
     */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(KnowledgeTopic::class, 'knowledge_topic_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin' => EntityOrigin::class,
            'confidence' => 'float',
        ];
    }
}
