<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Jobs\Contracts\WorksOnRun;
use App\Jobs\Middleware\WithinRun;
use App\Models\EntityMention;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Knowledge\Entities\ExistingKnowledge;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Finds what is known already about a client or project, a batch at a time: it
 * goes on in a job of its own, so it never runs into its timeout.
 */
class LinkKnowledge implements ShouldQueue, TenantAware, WorksOnRun
{
    use InteractsWithTenancy {
        middleware as tenancyMiddleware;
    }
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public function __construct(public int $runId, public string $part = 'facts', public int $after = 0)
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [...$this->tenancyMiddleware(), new WithinRun];
    }

    public function run(): ?Run
    {
        return Run::query()->find($this->runId);
    }

    public function handle(ExistingKnowledge $knowledge, RunLedger $ledger, RunRecorder $steps): void
    {
        $run = $this->run() ?? throw new RuntimeException('There is no run to work on.');
        $record = RunStep::query()->where('run_id', $run->id)->where('step', RunStepType::Link)->first();

        if ($record === null) {
            $ledger->begin($run);
            $record = $steps->start($run, RunStepType::Link, meta: ['looked' => 0, 'linked' => 0, 'asked' => 0]);
        }

        $done = $knowledge->batch($run, $this->part, $this->after);

        $record->update(['meta' => [
            ...($record->meta ?? []),
            ...array_map(fn (string $key): int => (int) ($record->meta[$key] ?? 0) + $done[$key], ['looked' => 'looked', 'linked' => 'linked', 'asked' => 'asked']),
        ]]);

        $next = $done['next'] !== null ? [$this->part, $done['next']] : $this->following();

        if ($next !== null) {
            self::dispatch($run->id, ...$next);

            return;
        }

        $steps->finish($record);
        $linked = (int) ($record->meta['linked'] ?? 0);

        if (EntityMention::query()->where('run_id', $run->id)->whereNull('settled_at')->whereHas('targets')->exists()) {
            $steps->wait($run, RunStepType::ConfirmEntities);
        }

        $ledger->complete($run, $linked > 0 ? RunOutcome::Linked : RunOutcome::NoAction);
        RefreshEntitySummaries::dispatchOnCommit();
    }

    /**
     * Runs outside the job middleware, so it sets the tenant itself.
     */
    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function () use ($exception): void {
            $run = $this->run();

            if ($run !== null && ! $run->isAbandoned()) {
                app(RunLedger::class)->fail($run, $exception?->getMessage() ?? (string) __('Processing failed.'));
            }
        });
    }

    /**
     * @return array{string, int}|null
     */
    private function following(): ?array
    {
        $at = array_search($this->part, ExistingKnowledge::PARTS, true);
        $part = $at === false ? null : (ExistingKnowledge::PARTS[$at + 1] ?? null);

        return $part === null ? null : [$part, 0];
    }
}
