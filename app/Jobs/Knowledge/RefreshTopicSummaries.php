<?php

namespace App\Jobs\Knowledge;

use App\Jobs\Concerns\DispatchesOnCommit;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Enrichment\TopicSummaryWriter;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites the overviews of the account's stale folders. Unique per account,
 * and a little later: several documents finishing, or one corrected and then
 * processed again, lead to one refresh. Unique until it starts: a change
 * while it runs is not lost.
 */
class RefreshTopicSummaries implements ShouldBeUniqueUntilProcessing, ShouldQueue, TenantAware
{
    use DispatchesOnCommit, InteractsWithTenancy, Queueable;

    public int $timeout = 900;

    public function __construct()
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
        // Documents finishing shortly after one another share one refresh.
        $this->delay((int) config('knowledge.topics.summary_delay_seconds'));
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantAccountId;
    }

    public function handle(AiGateway $ai, TopicSummaryWriter $writer): void
    {
        if ($ai->enabled()) {
            $writer->refreshStale();
        }

        // Written from the overviews, so after them.
        RefreshKnowledgeProfile::dispatchOnCommit();
    }
}
