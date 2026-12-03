<?php

namespace App\Jobs\Knowledge;

use App\Enums\AccountTopic;
use App\Enums\FactStatus;
use App\Events\AccountChanged;
use App\Facades\Tenancy;
use App\Models\DocumentVersion;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Statement;
use App\Services\Knowledge\Actions\LearnStatements;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Runs\CurrentRun;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Someone said that a name means something else: what is about it was held
 * against the wrong things and is judged again. Until that is done it cannot
 * be approved; when it fails, it stands as new, so nothing can expire by it.
 */
class JudgeClaims implements ShouldQueue, TenantAware
{
    use InteractsWithTenancy, Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    /**
     * @param  list<int>  $mentionIds
     */
    public function __construct(public array $mentionIds)
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
    }

    public function handle(LearnStatements $learning, FactReconciler $reconciler, CurrentRun $current): void
    {
        $targets = EntityMentionTarget::query()->whereIn('entity_mention_id', $this->mentionIds)->get();

        $statements = Statement::query()
            ->with('run')
            ->whereKey($targets->pluck('statement_id')->filter())
            ->get()
            ->filter(fn (Statement $statement): bool => $statement->isPending())
            ->groupBy('run_id');

        foreach ($statements as $group) {
            $run = $group->first()?->run;

            if ($run !== null && ! $run->isAbandoned()) {
                $current->during($run, fn () => $learning->judgeAgain($run, new Collection($group->all())));
            }
        }

        $facts = KnowledgeFact::query()
            ->whereKey($targets->pluck('knowledge_fact_id')->filter())
            ->where('status', FactStatus::Proposed)
            ->whereNotNull('document_version_id')
            ->get()
            ->groupBy('document_version_id');

        foreach ($facts as $versionId => $group) {
            $version = DocumentVersion::query()->find($versionId);
            $run = $version?->currentRun;

            if ($version === null || $run === null) {
                continue;
            }

            $this->clear($group->modelKeys());
            $current->during($run, fn (): array => $reconciler->reconcile($version));
        }

        $this->done();
    }

    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function (): void {
            $targets = EntityMentionTarget::query()->whereIn('entity_mention_id', $this->mentionIds)->get();

            // Not compared any more with what it was compared with before.
            $this->clear($targets->pluck('knowledge_fact_id')->filter()->all());

            Statement::query()
                ->whereKey($targets->pluck('statement_id')->filter())
                ->where(fn (Builder $query) => $query->where('review', 'pending'))
                ->whereNotNull('fact_id')
                ->update(['verdict' => 'new', 'existing_fact_id' => null, 'existing_statement' => null, 'explanation' => null, 'holds' => null, 'choice' => null]);

            $this->done();
        });
    }

    /**
     * @param  array<int, mixed>  $factIds
     */
    private function clear(array $factIds): void
    {
        KnowledgeFact::query()
            ->whereKey($factIds)
            ->where('status', FactStatus::Proposed)
            ->update(['review_verdict' => null, 'related_fact_id' => null, 'review_explanation' => null, 'review_holds' => null, 'review_choice' => null]);
    }

    private function done(): void
    {
        EntityMention::query()->whereKey($this->mentionIds)->update(['judging_at' => null]);

        AccountChanged::dispatch((int) $this->tenantAccountId, AccountTopic::Approvals);
    }
}
