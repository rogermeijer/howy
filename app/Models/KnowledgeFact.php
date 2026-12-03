<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\FactStatus;
use App\Enums\MentionAnswer;
use App\Services\Knowledge\Facts\FactSources;
use Database\Factories\KnowledgeFactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * An atomic claim taken from a core document ("employees get 25 days of leave").
 * Incoming mails will be checked against these for conflicts.
 *
 * @property int $id
 * @property int $account_id
 * @property string $source_type
 * @property int $source_id
 * @property int|null $document_id
 * @property int|null $document_version_id
 * @property int|null $section_id
 * @property int|null $chunk_id
 * @property string $statement
 * @property string|null $quote the words in the source that state it, as they stand there
 * @property string|null $subject
 * @property FactStatus $status
 * @property Carbon|null $ignored_at
 * @property int|null $ignored_by_user_id
 * @property bool $ignored_with_document set aside with its document, so it comes back with it
 * @property string|null $ignored_from the status it had before it was ignored
 * @property string|null $review_verdict
 * @property int|null $related_fact_id
 * @property string|null $review_explanation
 * @property 'new'|'known'|null $review_holds which side of a conflict Howy thinks holds
 * @property string|null $review_choice what a person chose while it waits: new or keep for a conflict, else add or omit
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_until
 * @property int|null $superseded_by_id
 * @property float|null $confidence
 * @property int|null $page_from
 * @property int|null $page_to
 * @property string $content_hash
 * @property list<float>|null $embedding
 * @property string|null $embedding_model
 * @property string $search_config
 * @property-read string|null $search_vector
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read DocumentVersion|Email $source
 * @property-read Document|null $document
 * @property-read DocumentVersion|null $version
 * @property-read DocumentSection|null $section
 * @property-read KnowledgeChunk|null $chunk
 * @property-read KnowledgeFact|null $supersededBy
 * @property-read KnowledgeFact|null $relatedFact
 * @property-read User|null $ignoredBy
 * @property-read Collection<int, KnowledgeTopicLink> $topicLinks
 * @property-read Collection<int, KnowledgeFactSource> $sources
 * @property-read Collection<int, EntityLink> $entityLinks
 * @property-read Collection<int, EntityMentionTarget> $mentionTargets
 */
#[Fillable([
    'source_type', 'source_id', 'document_id', 'document_version_id', 'section_id', 'chunk_id',
    'statement', 'quote', 'subject', 'status', 'ignored_at', 'ignored_by_user_id', 'ignored_with_document', 'ignored_from', 'review_verdict', 'related_fact_id', 'review_explanation', 'review_holds', 'review_choice', 'valid_from', 'valid_until', 'superseded_by_id',
    'confidence', 'page_from', 'page_to', 'content_hash', 'embedding', 'embedding_model',
    'search_config',
])]
#[Hidden(['embedding', 'search_vector'])]
class KnowledgeFact extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<KnowledgeFactFactory> */
    use HasFactory;

    /**
     * Every new fact is stated somewhere: its own source is its first.
     */
    protected static function booted(): void
    {
        static::created(fn (KnowledgeFact $fact) => app(FactSources::class)->recordPrimary($fact));
    }

    /**
     * Every place it is stated, its primary source included.
     *
     * @return HasMany<KnowledgeFactSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(KnowledgeFactSource::class);
    }

    /**
     * The document it is cited from, by name: also when that document was
     * removed and the fact kept.
     */
    public function documentTitle(): string
    {
        return $this->document->title ?? (string) $this->sources()->where('kind', 'document')->orderBy('id')->value('title');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<DocumentVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'document_version_id');
    }

    /**
     * The known fact this one duplicates or contradicts, found while its
     * document waited for review.
     *
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function relatedFact(): BelongsTo
    {
        return $this->belongsTo(KnowledgeFact::class, 'related_fact_id');
    }

    /**
     * @return BelongsTo<DocumentSection, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(DocumentSection::class, 'section_id');
    }

    /**
     * @return BelongsTo<KnowledgeChunk, $this>
     */
    public function chunk(): BelongsTo
    {
        return $this->belongsTo(KnowledgeChunk::class, 'chunk_id');
    }

    /**
     * @return BelongsTo<KnowledgeFact, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function ignoredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ignored_by_user_id');
    }

    public function isIgnored(): bool
    {
        return $this->status === FactStatus::Ignored;
    }

    /**
     * @return MorphMany<KnowledgeTopicLink, $this>
     */
    public function topicLinks(): MorphMany
    {
        return $this->morphMany(KnowledgeTopicLink::class, 'linkable');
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
     * Facts that are about one of these, or, without any, about the whole
     * organisation. One that waits is about what its mentions count as too
     * (EntityScope): a negative id is a mention nobody placed yet.
     *
     * @param  Builder<KnowledgeFact>  $query
     * @param  list<int>  $entityIds
     */
    #[Scope]
    protected function inScope(Builder $query, array $entityIds): void
    {
        $mentioned = fn (Builder $mention) => $mention->whereNull('answer')->orWhereIn('answer', [MentionAnswer::Existing, MentionAnswer::New]);
        // What counts already is not about what is only being asked.
        $waits = fn (Builder $query) => $query->where('knowledge_facts.status', FactStatus::Proposed);

        if ($entityIds === []) {
            $query->whereDoesntHave('entityLinks')->whereNot(fn (Builder $query) => $query->where($waits)->whereHas('mentionTargets.mention', $mentioned));

            return;
        }

        $mentions = array_values(array_map(abs(...), array_filter($entityIds, fn (int $id): bool => $id < 0)));

        $query->where(fn (Builder $query) => $query
            ->whereHas('entityLinks', fn (Builder $links) => $links->whereIn('entity_id', $entityIds))
            ->orWhere(fn (Builder $query) => $query->where($waits)->where(fn (Builder $query) => $query
                ->whereHas('mentionTargets.mention', fn (Builder $mention) => $mention->whereIn('entity_id', $entityIds))
                ->when($mentions !== [], fn (Builder $query) => $query->orWhereHas('mentionTargets', fn (Builder $targets) => $targets->whereIn('entity_mention_id', $mentions))))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FactStatus::class,
            'ignored_at' => 'datetime',
            'ignored_with_document' => 'boolean',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'confidence' => 'float',
            'embedding' => AsVector::class,
        ];
    }
}
