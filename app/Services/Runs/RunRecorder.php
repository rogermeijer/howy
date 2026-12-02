<?php

namespace App\Services\Runs;

use App\Enums\ConfirmationAudience;
use App\Enums\ConfirmationChannel;
use App\Enums\ConfirmationResolution;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\User;
use Throwable;

/**
 * Records one step of a run for its timeline: when it ran, how often, what it
 * produced and why it failed, or whom it waits for.
 */
class RunRecorder
{
    /**
     * @param  callable(RunStep): (array<string, mixed>|null)  $work  returns meta to keep
     */
    public function run(Run $run, RunStepType $step, callable $work): void
    {
        $record = $this->open($run, $step, ['status' => StepStatus::Running]);

        try {
            $meta = $work($record);
        } catch (Throwable $e) {
            $record->update(['status' => StepStatus::Failed, 'finished_at' => now(), 'error' => $e->getMessage()]);

            throw $e;
        }

        $record->update([
            'status' => StepStatus::Succeeded,
            'finished_at' => now(),
            'meta' => $meta === null ? $record->meta : [...($record->meta ?? []), ...$meta],
        ]);
    }

    /**
     * Open a step that finishes later, e.g. when a batch comes back.
     *
     * @param  array<string, mixed>  $meta
     */
    public function start(Run $run, RunStepType $step, ?string $batchId = null, array $meta = []): RunStep
    {
        return $this->open($run, $step, ['status' => StepStatus::Running, 'provider_batch_id' => $batchId, 'meta' => $meta]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function finish(RunStep $record, ?string $error = null, array $meta = []): void
    {
        $record->update([
            'status' => $error === null ? StepStatus::Succeeded : StepStatus::Failed,
            'finished_at' => now(),
            'error' => $error,
            'meta' => [...($record->meta ?? []), ...$meta],
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function skip(Run $run, RunStepType $step, string $reason, array $meta = []): void
    {
        $this->open($run, $step, ['status' => StepStatus::Skipped, 'finished_at' => now(), 'meta' => ['reason' => $reason, ...$meta]]);
    }

    /**
     * A step that waits for the account's administrators, in the app. Asking
     * one person, by mail say, is the same step with someone else asked.
     */
    public function wait(Run $run, RunStepType $step): RunStep
    {
        return $this->open($run, $step, [
            'status' => StepStatus::Waiting,
            'requires_confirmation' => true,
            'asked' => ConfirmationAudience::Admins,
            'channel' => ConfirmationChannel::App,
            'resolution' => null,
            'resolved_by_user_id' => null,
            'resolved_at' => null,
        ]);
    }

    public function resolve(RunStep $record, ConfirmationResolution $resolution, ?User $by = null): void
    {
        $record->update([
            'status' => $resolution === ConfirmationResolution::Withdrawn ? StepStatus::Skipped : StepStatus::Succeeded,
            'finished_at' => now(),
            'resolution' => $resolution,
            'resolved_by_user_id' => $by?->id,
            'resolved_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function open(Run $run, RunStepType $step, array $attributes): RunStep
    {
        $record = RunStep::query()->firstOrNew(['run_id' => $run->id, 'step' => $step]);

        $record->fill([
            'attempts' => $record->exists ? $record->attempts + 1 : 1,
            'started_at' => now(),
            'finished_at' => null,
            'error' => null,
            ...$attributes,
        ])->save();

        return $record;
    }
}
