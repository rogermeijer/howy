<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AccountTopic;
use App\Enums\ConfirmationAudience;
use App\Enums\ConfirmationChannel;
use App\Enums\ConfirmationResolution;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Events\AccountChanged;
use Database\Factories\RunStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step of a run, with its outcome. A step that needs confirming waits for
 * a person: who is asked, through what, and how they decided. What the steps
 * cost is recorded separately in ai_usage_records.
 *
 * @property int $id
 * @property int $account_id
 * @property int $run_id
 * @property RunStepType $step
 * @property StepStatus $status
 * @property int $attempts
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property string|null $provider_batch_id
 * @property array<string, mixed>|null $meta
 * @property bool $requires_confirmation
 * @property ConfirmationAudience|null $asked
 * @property string|null $asked_email
 * @property ConfirmationChannel|null $channel
 * @property ConfirmationResolution|null $resolution
 * @property int|null $resolved_by_user_id
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run $run
 * @property-read User|null $resolvedBy
 */
#[Fillable([
    'run_id', 'step', 'status', 'attempts', 'started_at', 'finished_at', 'error', 'provider_batch_id', 'meta',
    'requires_confirmation', 'asked', 'asked_email', 'channel', 'resolution', 'resolved_by_user_id', 'resolved_at',
])]
class RunStep extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<RunStepFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'requires_confirmation' => false,
    ];

    /**
     * A step that comes to wait for someone, or stops waiting, moves the
     * count in the top bar.
     */
    protected static function booted(): void
    {
        static::saved(function (RunStep $step): void {
            $waited = $step->wasRecentlyCreated ? null : $step->getOriginal('status');

            if (($step->status === StepStatus::Waiting) !== ($waited === StepStatus::Waiting)) {
                AccountChanged::dispatch($step->account_id, AccountTopic::Approvals);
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
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step' => RunStepType::class,
            'status' => StepStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'meta' => 'array',
            'requires_confirmation' => 'boolean',
            'asked' => ConfirmationAudience::class,
            'channel' => ConfirmationChannel::class,
            'resolution' => ConfirmationResolution::class,
            'resolved_at' => 'datetime',
        ];
    }
}
