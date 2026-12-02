<?php

namespace App\Console\Commands;

use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\CollectEnrichmentBatch;
use App\Models\Account;
use App\Models\RunStep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Batches finish on the provider's schedule, not ours: check the running ones
 * and collect what is done.
 */
#[Signature('knowledge:poll-batches')]
#[Description('Collect finished enrichment batches for every account')]
class PollKnowledgeBatches extends Command
{
    public function handle(): int
    {
        $queued = 0;

        Account::query()->each(function (Account $account) use (&$queued): void {
            Tenancy::for($account, function () use (&$queued): void {
                RunStep::query()
                    ->with('run')
                    ->where('step', RunStepType::Enrich)
                    ->where('status', StepStatus::Running)
                    ->whereNotNull('provider_batch_id')
                    ->whereHas('run', fn ($query) => $query->whereNull('superseded_at')->whereNotNull('document_version_id')->whereIn('status', RunStatus::active()))
                    ->get()
                    ->each(function (RunStep $step) use (&$queued): void {
                        CollectEnrichmentBatch::dispatchOnCommit((int) $step->run->document_version_id, $step->run_id);
                        $queued++;
                    });
            });
        });

        $this->components->info("Checking {$queued} batches.");

        return self::SUCCESS;
    }
}
