<?php

namespace App\Jobs\Knowledge;

use App\Jobs\Concerns\DispatchesOnCommit;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Entities\EntitySummaryWriter;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites the overviews of what something changed about. Unique per account,
 * and a little later: a run of changes leads to one refresh.
 */
class RefreshEntitySummaries implements ShouldBeUniqueUntilProcessing, ShouldQueue, TenantAware
{
    use DispatchesOnCommit, InteractsWithTenancy, Queueable;

    public int $timeout = 900;

    public function __construct()
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
        $this->delay(now()->addSeconds((int) config('knowledge.entities.summary_delay_seconds')));
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantAccountId;
    }

    public function handle(AiGateway $ai, EntitySummaryWriter $writer): void
    {
        if ($ai->enabled()) {
            $writer->refreshStale();
        }
    }
}
