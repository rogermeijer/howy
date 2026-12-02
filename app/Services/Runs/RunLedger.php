<?php

namespace App\Services\Runs;

use App\Enums\ConfirmationResolution;
use App\Enums\EmailIntent;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\StepStatus;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one place that starts runs and says where they stand.
 *
 * A run's own work comes first: queued, running, then done (worked_at) or
 * failed. Once it is done the run stands where what it set off stands: busy
 * while one of its runs is, waiting for a person while a step of any of them
 * does, failed when one failed, and done when all are. That is settled for a
 * whole tree at once, with its top run locked, so two runs finishing at the
 * same moment never miss each other. Runs replaced or called off do not count.
 */
class RunLedger
{
    public function __construct(private readonly RunRecorder $steps) {}

    public function start(
        RunKind $kind,
        RunTrigger $trigger,
        ?Email $email = null,
        ?DocumentVersion $version = null,
        ?Run $parent = null,
        ?User $by = null,
        ?Run $previous = null,
        ?string $title = null,
    ): Run {
        $run = Run::create([
            'kind' => $kind,
            'trigger' => $trigger,
            'parent_id' => $parent?->id,
            'root_id' => $parent?->rootKey(),
            'email_id' => $email?->id,
            'document_version_id' => $version?->id,
            'triggered_by_user_id' => $by?->id,
            'previous_run_id' => $previous?->id,
            'title' => Str::limit($title ?? $email->subject ?? $version->original_filename ?? '', 250, '') ?: null,
            'status' => RunStatus::Queued,
        ]);

        if ($parent !== null) {
            $this->settle($run);
        }

        return $run;
    }

    /**
     * Its work starts, or starts over after a failed attempt.
     */
    public function begin(Run $run): void
    {
        $run->update(['status' => RunStatus::Running, 'started_at' => $run->started_at ?? now(), 'worked_at' => null, 'finished_at' => null, 'error' => null]);
        $this->settle($run);
    }

    /**
     * Its own work is done. An error here is one it got over: the work stands
     * without what failed.
     */
    public function complete(Run $run, ?RunOutcome $outcome = null, ?string $error = null): void
    {
        $run->update(['worked_at' => now(), 'outcome' => $outcome ?? $run->outcome, 'error' => $error]);
        $this->settle($run);
    }

    public function fail(Run $run, string $error): void
    {
        $run->update(['status' => RunStatus::Failed, 'error' => Str::limit($error, 500), 'finished_at' => now()]);
        $this->settle($run);
    }

    /**
     * Called off: what it worked on is gone.
     */
    public function cancel(Run $run): void
    {
        $this->close($run);
        $run->update(['status' => RunStatus::Cancelled, 'finished_at' => $run->finished_at ?? now()]);
        $this->settle($run);
    }

    /**
     * Replaced by a newer run. What was still underway, or waiting for
     * someone, ends here; what it brought stays as it was.
     */
    public function supersede(Run $run): void
    {
        $this->close($run);

        $run->update([
            'superseded_at' => now(),
            ...($run->status === RunStatus::Done || $run->status === RunStatus::Failed ? [] : ['status' => RunStatus::Cancelled, 'finished_at' => $run->finished_at ?? now()]),
        ]);

        $this->settle($run);
    }

    /**
     * A step of it waits for the administrators.
     */
    public function wait(Run $run, RunStepType $step): void
    {
        $this->steps->wait($run, $step);
        $this->settle($run);
    }

    /**
     * Someone decided on a step that waited.
     */
    public function resolve(Run $run, RunStepType $step, ConfirmationResolution $resolution, ?User $by = null, ?RunOutcome $outcome = null): void
    {
        $record = RunStep::query()->where('run_id', $run->id)->where('step', $step)->where('status', StepStatus::Waiting)->first();

        if ($record !== null) {
            $this->steps->resolve($record, $resolution, $by);
        }

        if ($outcome !== null) {
            $run->update(['outcome' => $outcome]);
        }

        $this->settle($run);
    }

    /**
     * Where every run of this run's tree stands.
     */
    public function settle(Run $run): void
    {
        $root = $run->rootKey();

        DB::transaction(function () use ($root): void {
            Run::query()->whereKey($root)->lockForUpdate()->first();

            $tree = Run::query()
                ->where(fn ($query) => $query->whereKey($root)->orWhere('root_id', $root))
                ->with(['steps', 'reading'])
                ->orderByDesc('id')
                ->get();

            // Set off later, so higher ids: children come before their parent.
            foreach ($tree as $item) {
                $this->place($item, $tree);
            }
        });

        $run->refresh();
    }

    /**
     * @param  Collection<int, Run>  $tree
     */
    private function place(Run $run, Collection $tree): void
    {
        // Its own work is not done, or was called off: that is where it stands.
        if ($run->worked_at === null || $run->isAbandoned()) {
            return;
        }

        $children = $tree->filter(fn (Run $child): bool => $child->parent_id === $run->id && ! $child->isAbandoned());
        $waits = $run->steps->contains(fn (RunStep $step): bool => $step->status === StepStatus::Waiting);
        $statuses = [$waits ? RunStatus::ActionRequired : RunStatus::Done, ...$children->map(fn (Run $child): RunStatus => $child->status)->all()];

        $status = match (true) {
            array_filter($statuses, fn (RunStatus $status): bool => $status->isActive()) !== [] => RunStatus::Running,
            in_array(RunStatus::ActionRequired, $statuses, true) => RunStatus::ActionRequired,
            in_array(RunStatus::Failed, $statuses, true) => RunStatus::Failed,
            default => RunStatus::Done,
        };

        $run->update([
            'status' => $status,
            'outcome' => $run->kind === RunKind::Read ? $this->outcomeOf($run, $children) : $run->outcome,
            'finished_at' => in_array($status, [RunStatus::Done, RunStatus::Failed], true) ? ($run->finished_at ?? now()) : null,
        ]);
    }

    /**
     * What came of reading a mail: what came of what it was mainly for, else
     * of the rest.
     *
     * @param  Collection<int, Run>  $children
     */
    private function outcomeOf(Run $run, Collection $children): ?RunOutcome
    {
        $answers = $children->where('kind', RunKind::Answer);
        $texts = $children->filter(fn (Run $child): bool => $child->learnsFromText());
        $documents = $children->filter(fn (Run $child): bool => $child->kind === RunKind::Learn && ! $child->learnsFromText());

        $ordered = $run->reading?->intent === EmailIntent::Information
            ? $texts->concat($answers)
            : $answers->concat($texts);

        $outcomes = [
            ...$ordered->map(fn (Run $child): ?RunOutcome => $child->outcome)->all(),
            ...$this->mostTelling($documents),
        ];

        foreach ($outcomes as $outcome) {
            if ($outcome !== null && $outcome !== RunOutcome::NoAction) {
                return $outcome;
            }
        }

        return $run->outcome;
    }

    /**
     * Several documents: one that was proposed says more than one turned down.
     *
     * @param  Collection<int, Run>  $documents
     * @return list<RunOutcome>
     */
    private function mostTelling(Collection $documents): array
    {
        $order = [RunOutcome::Added, RunOutcome::Published, RunOutcome::Duplicate, RunOutcome::Rejected];
        $found = $documents->map(fn (Run $child): ?RunOutcome => $child->outcome)->all();

        return array_values(array_filter($order, fn (RunOutcome $outcome): bool => in_array($outcome, $found, true)));
    }

    private function close(Run $run): void
    {
        foreach (RunStep::query()->where('run_id', $run->id)->whereIn('status', [StepStatus::Waiting, StepStatus::Running])->get() as $step) {
            $step->status === StepStatus::Waiting
                ? $this->steps->resolve($step, ConfirmationResolution::Withdrawn)
                : $step->update(['status' => StepStatus::Skipped, 'finished_at' => now()]);
        }
    }
}
