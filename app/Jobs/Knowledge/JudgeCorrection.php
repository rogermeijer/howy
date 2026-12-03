<?php

namespace App\Jobs\Knowledge;

use App\Enums\CorrectionStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Jobs\Contracts\WorksOnRun;
use App\Jobs\Middleware\WithinRun;
use App\Models\KnowledgeCorrection;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Knowledge\Entities\KnowledgeCorrections;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Holds what a correction moves against what holds where it goes. Where
 * nothing contradicts it, it goes; else it waits for the check page. Judging
 * that keeps failing never lets anything through unjudged: then a person
 * decides on each of it.
 */
class JudgeCorrection implements ShouldQueue, TenantAware, WorksOnRun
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

    public function __construct(public int $runId)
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

    public function handle(KnowledgeCorrections $corrections, RunLedger $ledger, RunRecorder $steps): void
    {
        $run = $this->run();
        $correction = $run === null ? null : KnowledgeCorrection::query()->where('run_id', $run->id)->first();

        // Replaced by a later answer, or decided some other way meanwhile.
        if ($run === null || $correction === null || $correction->status !== CorrectionStatus::Judging) {
            return;
        }

        $ledger->begin($run);
        $conflicts = [];

        $steps->run($run, RunStepType::Correct, function (RunStep $record) use ($corrections, $correction, &$conflicts): array {
            try {
                $conflicts = $corrections->judge($correction);
                $judged = true;
            } catch (Throwable $e) {
                if ($this->attempts() < $this->tries) {
                    throw $e;
                }

                report($e);
                $conflicts = $corrections->unjudged($correction);
                $judged = false;
            }

            return ['facts' => $corrections->widening($correction)->count(), 'conflicts' => count($conflicts), 'judged' => $judged];
        });

        $corrections->settle($correction, $conflicts);
        $ledger->complete($run, $conflicts === [] ? RunOutcome::Corrected : null);
    }

    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function () use ($exception): void {
            $run = $this->run();

            if ($run !== null && ! $run->isAbandoned()) {
                app(RunLedger::class)->fail($run, $exception?->getMessage() ?? (string) __('Processing failed.'));
            }
        });
    }
}
