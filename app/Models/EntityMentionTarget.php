<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something that waits and is about a mention: exactly one of a statement, a
 * fact or a document version. Approving turns it into a link.
 *
 * @property int $id
 * @property int $account_id
 * @property int $entity_mention_id
 * @property int|null $statement_id
 * @property int|null $knowledge_fact_id
 * @property int|null $document_version_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read EntityMention $mention
 * @property-read Statement|null $statement
 * @property-read KnowledgeFact|null $fact
 * @property-read DocumentVersion|null $documentVersion
 */
#[Fillable(['entity_mention_id', 'statement_id', 'knowledge_fact_id', 'document_version_id'])]
class EntityMentionTarget extends Model
{
    use BelongsToAccount;

    /**
     * @return BelongsTo<EntityMention, $this>
     */
    public function mention(): BelongsTo
    {
        return $this->belongsTo(EntityMention::class, 'entity_mention_id');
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
}
