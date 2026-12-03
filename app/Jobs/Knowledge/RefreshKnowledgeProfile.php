<?php

namespace App\Jobs\Knowledge;

use App\Jobs\Concerns\DispatchesOnCommit;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use App\Services\Knowledge\Review\DocumentFit;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Brings the description of what the knowledge base is about up to date with
 * what was approved, and holds the documents that wait against it again when
 * it changed. Unique until it starts: an approval while it runs is not lost.
 */
class RefreshKnowledgeProfile implements ShouldBeUniqueUntilProcessing, ShouldQueue, TenantAware
{
    use DispatchesOnCommit, InteractsWithTenancy, Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    /**
     * @param  bool  $judgeAgain  also when Howy has nothing to change
     */
    public function __construct(public bool $judgeAgain = false)
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->tenantAccountId.($this->judgeAgain ? '-judge' : '');
    }

    public function handle(KnowledgeProfileWriter $profiles, DocumentFit $fit): void
    {
        $changed = $profiles->refresh();

        if ($changed || $this->judgeAgain) {
            $fit->judgeWaiting();
        }
    }
}
