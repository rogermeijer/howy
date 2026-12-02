<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AccountTopic;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\StepStatus;
use App\Events\AccountChanged;
use Database\Factories\RunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One piece of work Howy does, whatever set it off: reading a mail, answering
 * a question, learning from statements or from a document. A mail or a
 * document only says what it is; what is done with it, where that stands and
 * who has to act is here.
 *
 * Reading a mail sets off other runs, its children. A run works on one thing:
 * five attachments are five runs. RunLedger is the one place that changes a
 * run's status.
 *
 * @property int $id
 * @property int $account_id
 * @property int|null $parent_id
 * @property int|null $root_id
 * @property RunKind $kind
 * @property RunTrigger $trigger
 * @property int|null $triggered_by_user_id
 * @property int|null $email_id
 * @property int|null $document_version_id
 * @property int|null $entity_id what it looks for knowledge about
 * @property int|null $entity_type_id or a whole kind
 * @property string|null $title
 * @property RunStatus $status
 * @property RunOutcome|null $outcome
 * @property string|null $error
 * @property int|null $previous_run_id
 * @property Carbon|null $superseded_at
 * @property Carbon|null $started_at
 * @property Carbon|null $worked_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run|null $parent
 * @property-read Run|null $root
 * @property-read Email|null $email
 * @property-read DocumentVersion|null $documentVersion
 * @property-read User|null $triggeredBy
 * @property-read Collection<int, Run> $children
 * @property-read Collection<int, Run> $currentChildren
 * @property-read Collection<int, RunStep> $steps
 * @property-read EmailReading|null $reading
 * @property-read Answer|null $answer
 * @property-read Collection<int, Statement> $statements
 * @property-read Collection<int, OutboundMail> $outboundMails
 */
#[Fillable([
    'parent_id', 'root_id', 'kind', 'trigger', 'triggered_by_user_id', 'email_id', 'document_version_id', 'entity_id', 'entity_type_id', 'title',
    'status', 'outcome', 'error', 'previous_run_id', 'superseded_at', 'started_at', 'worked_at', 'finished_at',
])]
class Run extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<RunFactory> */
    use HasFactory;

    /**
     * Mirror the column defaults, so a new row knows them before it is read back.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'queued',
    ];

    /**
     * Open pages follow what Howy does as it goes.
     */
    protected static function booted(): void
    {
        static::saved(function (Run $run): void {
            if ($run->wasRecentlyCreated || $run->wasChanged(['status', 'outcome', 'superseded_at'])) {
                AccountChanged::dispatch($run->account_id, AccountTopic::Runs);
            }
        });
    }

    /**
     * Not replaced by a newer run.
     *
     * @param  Builder<Run>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('superseded_at'));
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    /**
     * @return HasMany<Run, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    /**
     * @return HasMany<Run, $this>
     */
    public function currentChildren(): HasMany
    {
        return $this->children()->whereNull('superseded_at');
    }

    /**
     * @return BelongsTo<Email, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }

    /**
     * @return BelongsTo<DocumentVersion, $this>
     */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    /**
     * @return HasMany<RunStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(RunStep::class)->orderBy('id');
    }

    /**
     * How the mail was read, for a run that reads one.
     *
     * @return HasOne<EmailReading, $this>
     */
    public function reading(): HasOne
    {
        return $this->hasOne(EmailReading::class);
    }

    /**
     * @return HasOne<Answer, $this>
     */
    public function answer(): HasOne
    {
        return $this->hasOne(Answer::class);
    }

    /**
     * @return HasMany<Statement, $this>
     */
    public function statements(): HasMany
    {
        return $this->hasMany(Statement::class)->orderBy('position');
    }

    /**
     * @return HasMany<OutboundMail, $this>
     */
    public function outboundMails(): HasMany
    {
        return $this->hasMany(OutboundMail::class)->orderBy('id');
    }

    /**
     * The run at the top of its tree.
     */
    public function rootKey(): int
    {
        return $this->root_id ?? $this->id;
    }

    /**
     * Learns from the statements of a mail, not from a document.
     */
    public function learnsFromText(): bool
    {
        return $this->kind === RunKind::Learn && $this->email_id !== null;
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * Replaced or called off: work still queued for it stops.
     */
    public function isAbandoned(): bool
    {
        return $this->isSuperseded() || $this->status === RunStatus::Cancelled;
    }

    public function waitingStep(RunStepType $step): ?RunStep
    {
        return $this->steps->first(fn (RunStep $item): bool => $item->step === $step && $item->status === StepStatus::Waiting);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => RunKind::class,
            'trigger' => RunTrigger::class,
            'status' => RunStatus::class,
            'outcome' => RunOutcome::class,
            'superseded_at' => 'datetime',
            'started_at' => 'datetime',
            'worked_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
