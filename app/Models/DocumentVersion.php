<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\ConfirmationResolution;
use App\Enums\DocumentFormat;
use App\Enums\KnowledgeFit;
use App\Enums\ProcessingStatus;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\SourceKind;
use Database\Factories\DocumentVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;

/**
 * One uploaded file of a document. Everything derived from it — sections,
 * chunks, facts — points back here, so every answer can name the version,
 * section and page it came from.
 *
 * @property int $id
 * @property int $account_id
 * @property int $document_id
 * @property int $version_number
 * @property string $original_filename
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $disk
 * @property string $path
 * @property string $sha256
 * @property string|null $text_sha256
 * @property array{kind: string, document_id?: int|null, version_number?: int|null, score?: float|null, reason?: string|null}|null $placement
 * @property array{verdict: string, reason: string|null, sections: int, unfitting: int, headings: list<string>, hashes?: list<string>}|null $fit whether it belongs in the knowledge base
 * @property 'add'|'omit'|null $review_choice what a person chose while it waits
 * @property array<string, bool>|null $left_out content hash of a section => left out, or taken in on purpose
 * @property int|null $page_count
 * @property string|null $extracted_path
 * @property int|null $uploaded_by_user_id
 * @property Carbon|null $processed_at
 * @property Carbon|null $approved_at
 * @property int|null $approved_by_user_id
 * @property Carbon|null $rejected_at
 * @property string|null $rejection_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Document $document
 * @property-read User|null $uploadedBy
 * @property-read User|null $approvedBy
 * @property-read Collection<int, DocumentSection> $sections
 * @property-read Collection<int, KnowledgeChunk> $chunks
 * @property-read Collection<int, KnowledgeFact> $facts
 * @property-read Collection<int, Run> $runs
 * @property-read Run|null $currentRun
 * @property-read Collection<int, DocumentSource> $sources
 * @property-read KnowledgeSummary|null $summary
 * @property-read Collection<int, EntityLink> $entityLinks
 * @property-read Collection<int, EntityMentionTarget> $mentionTargets
 */
#[Fillable([
    'document_id', 'version_number', 'original_filename', 'mime_type', 'size_bytes',
    'disk', 'path', 'sha256', 'text_sha256', 'page_count', 'extracted_path', 'placement', 'fit', 'review_choice', 'left_out',
    'uploaded_by_user_id', 'processed_at', 'approved_at', 'approved_by_user_id',
    'rejected_at', 'rejection_reason',
])]
class DocumentVersion extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<DocumentVersionFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return HasMany<DocumentSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(DocumentSection::class)->orderBy('ordinal');
    }

    /**
     * @return MorphMany<KnowledgeChunk, $this>
     */
    public function chunks(): MorphMany
    {
        return $this->morphMany(KnowledgeChunk::class, 'source')->orderBy('ordinal');
    }

    /**
     * @return MorphMany<KnowledgeFact, $this>
     */
    public function facts(): MorphMany
    {
        return $this->morphMany(KnowledgeFact::class, 'source');
    }

    /**
     * Every time it was processed.
     *
     * @return HasMany<Run, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class)->where('kind', RunKind::Learn)->orderBy('id');
    }

    /**
     * The run it is processed in, or was last. A copy that turned out to hold
     * the same text points here too, but processed nothing.
     *
     * @return HasOne<Run, $this>
     */
    public function currentRun(): HasOne
    {
        return $this->hasOne(Run::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query
            ->where('kind', RunKind::Learn)
            ->whereNull('superseded_at')
            ->whereRaw("outcome is distinct from 'duplicate'"));
    }

    /**
     * Every upload and every mail that brought this file.
     *
     * @return HasMany<DocumentSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(DocumentSource::class)->orderBy('id');
    }

    /**
     * Shared by mail rather than uploaded on purpose: its facts are proposed
     * like those of a mail, and count as supplementary.
     */
    public function isFromMail(): bool
    {
        $sources = $this->relationLoaded('sources') ? $this->sources : $this->sources()->get();

        return $sources->contains(fn (DocumentSource $source): bool => $source->kind === SourceKind::Mail);
    }

    /**
     * @return MorphOne<KnowledgeSummary, $this>
     */
    public function summary(): MorphOne
    {
        return $this->morphOne(KnowledgeSummary::class, 'summarizable');
    }

    /**
     * What kind of file it is, from the mime type it was stored with.
     */
    public function format(): DocumentFormat
    {
        return DocumentFormat::detect($this->original_filename, $this->mime_type) ?? DocumentFormat::Pdf;
    }

    public function isPdf(): bool
    {
        return $this->format() === DocumentFormat::Pdf;
    }

    /**
     * Approved by an administrator: its content may be searched.
     */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /**
     * Kept out. Only the row is left, so the same file is recognised when it
     * is sent again.
     */
    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    /**
     * Kept out by a person rather than by Howy, which always says why.
     */
    public function wasTurnedDown(): bool
    {
        return $this->isRejected() && $this->rejection_reason === null;
    }

    /**
     * Who last kept it out, and when; also when it was taken in again since.
     *
     * @return array{by: string|null, at: string|null}|null
     */
    public function turnedDown(): ?array
    {
        if ($this->isRejected() && ! $this->wasTurnedDown()) {
            return null;
        }

        $step = RunStep::query()
            ->with('resolvedBy')
            ->where('step', RunStepType::ConfirmPublish)
            ->where('resolution', ConfirmationResolution::Rejected)
            ->whereHas('run', fn (Builder $runs) => $runs->where('document_version_id', $this->id))
            ->orderByDesc('resolved_at')
            ->first();

        return match (true) {
            $step !== null => ['by' => $step->resolvedBy?->name, 'at' => $step->resolved_at?->toIso8601String()],
            // It failed, so nobody was asked.
            $this->isRejected() => ['by' => null, 'at' => $this->rejected_at?->toIso8601String()],
            default => null,
        };
    }

    /**
     * Kept out: by whom and when, or why Howy did.
     *
     * @return array{by: string|null, at: string|null, reason: string|null}|null
     */
    public function keptOut(): ?array
    {
        return $this->isRejected() ? [...($this->turnedDown() ?? ['by' => null, 'at' => null]), 'reason' => $this->rejection_reason] : null;
    }

    /**
     * Fully processed and waiting for an administrator: nothing of it is
     * searched until it is approved.
     */
    public function awaitsApproval(): bool
    {
        return ! $this->isApproved() && ! $this->isRejected() && $this->currentRun?->waitingStep(RunStepType::ConfirmPublish) !== null;
    }

    /**
     * What it comes down to for whoever looks at it: the state of the version
     * itself (published, rejected) and where its run is.
     */
    public function displayStatus(): ProcessingStatus
    {
        $run = $this->currentRun;

        return match (true) {
            $this->isRejected() => ProcessingStatus::Rejected,
            $run === null => $this->isApproved() ? ProcessingStatus::Ready : ProcessingStatus::Queued,
            $run->status === RunStatus::Failed => ProcessingStatus::Failed,
            $run->status === RunStatus::ActionRequired => ProcessingStatus::Review,
            $run->status === RunStatus::Queued => ProcessingStatus::Queued,
            $run->status === RunStatus::Running => $this->stepStatus($run),
            // Published: its content is there, also when a later step failed.
            $this->isApproved() => ProcessingStatus::Ready,
            default => ProcessingStatus::Queued,
        };
    }

    /**
     * How it holds against what the knowledge base is about; null when that
     * was not judged.
     */
    public function knowledgeFit(): ?KnowledgeFit
    {
        return KnowledgeFit::tryFrom($this->fit['verdict'] ?? '');
    }

    /**
     * What a page says of it when it may not belong; null when it does, or
     * was not judged.
     *
     * @return array{verdict: string, label: string, reason: string|null, sections: int, unfitting: int, headings: list<string>, hashes?: list<string>}|null
     */
    public function misfit(): ?array
    {
        $fit = $this->knowledgeFit();

        return $this->fit === null || $fit === null || $fit === KnowledgeFit::Fits ? null : [...$this->fit, 'label' => $fit->label()];
    }

    private function stepStatus(Run $run): ProcessingStatus
    {
        $step = $run->steps->sortBy([['started_at', 'desc'], ['id', 'desc']])->first()?->step;

        return match ($step) {
            null => ProcessingStatus::Queued,
            RunStepType::Extract => ProcessingStatus::Extracting,
            RunStepType::Place, RunStepType::Structure => ProcessingStatus::Structuring,
            RunStepType::Contextualize => ProcessingStatus::Contextualizing,
            RunStepType::Embed => ProcessingStatus::Embedding,
            default => ProcessingStatus::Enriching,
        };
    }

    /**
     * The published version this one follows, if any. A version waiting for
     * review is compared with what is live, never with another draft.
     */
    public function previous(): ?self
    {
        return self::query()
            ->where('document_id', $this->document_id)
            ->where('version_number', '<', $this->version_number)
            ->whereNotNull('approved_at')
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * The sections a person left out, by content hash: what they say is not
     * used, nor found.
     *
     * @return list<string>
     */
    public function leftOutHashes(): array
    {
        return array_map(strval(...), array_keys(array_filter($this->left_out ?? [])));
    }

    /**
     * Swap in one go: this version's chunks become the ones that answer for
     * the document, but for the sections left out; every other version's stop.
     */
    public function makeCurrent(): void
    {
        $chunks = KnowledgeChunk::query()->where('document_id', $this->document_id)->where('source_type', 'document_version');

        (clone $chunks)->where('source_id', '!=', $this->id)->update(['is_current' => false]);
        (clone $chunks)->where('source_id', $this->id)->update(['is_current' => true]);

        (clone $chunks)
            ->where('source_id', $this->id)
            ->whereIn('section_id', $this->sections()->whereIn('content_hash', $this->leftOutHashes())->select('id'))
            ->update(['is_current' => false]);

        // A document set aside is not searched, whichever version it is at.
        if (Document::query()->whereKey($this->document_id)->whereNotNull('ignored_at')->exists()) {
            (clone $chunks)->update(['is_current' => false]);
        }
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
            'processed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'placement' => 'array',
            'fit' => 'array',
            'left_out' => 'array',
        ];
    }
}
