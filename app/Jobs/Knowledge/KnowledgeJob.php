<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Jobs\Contracts\WorksOnRun;
use App\Jobs\Middleware\WithinRun;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Runs\LearnRunFinisher;
use App\Services\Runs\RunLedger;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;
use Throwable;

/**
 * A step of the run that learns from one document version. Steps run as a
 * chain on the knowledge queue; each carries the version id and the run id,
 * never a model, because SerializesModels would re-fetch it before the tenant
 * context exists. A step whose run was replaced meanwhile does nothing.
 */
abstract class KnowledgeJob implements ShouldQueue, TenantAware, WorksOnRun
{
    use InteractsWithTenancy {
        middleware as tenancyMiddleware;
    }
    use Queueable;

    public int $tries = 3;

    /** Large documents take a while to extract and contextualise. */
    public int $timeout = 900;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /** Not promoted: jobs queued before runs existed carry none. */
    public ?int $runId = null;

    /**
     * Read anew on purpose: what the version had makes way, instead of being
     * kept where it reads the same (SectionReuse). Not promoted either.
     */
    public bool $afresh = false;

    public function __construct(public int $versionId, ?int $runId = null)
    {
        $this->runId = $runId;
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
    }

    public function afresh(bool $afresh = true): static
    {
        $this->afresh = $afresh;

        return $this;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [...$this->tenancyMiddleware(), new WithinRun];
    }

    /**
     * The run it works on. A version that was removed, merged or moved away
     * meanwhile has nothing left to work on.
     */
    public function run(): ?Run
    {
        $version = DocumentVersion::query()->find($this->versionId);
        $run = $this->runId !== null ? Run::query()->find($this->runId) : $version?->currentRun;

        if ($version === null && $run !== null && ! $run->isAbandoned() && $run->worked_at === null) {
            app(RunLedger::class)->cancel($run);

            return null;
        }

        return $version === null ? null : $run;
    }

    protected function currentRun(): Run
    {
        return $this->run() ?? throw new RuntimeException('There is no run to work on.');
    }

    /**
     * On the last attempt an optional step gives up instead of failing the
     * chain: the document stays findable without what that step adds.
     */
    protected function isLastAttempt(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob || $this->attempts() >= $this->tries;
    }

    /**
     * Runs outside the job middleware, so it sets the tenant itself.
     */
    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function () use ($exception): void {
            $run = $this->run();
            $version = DocumentVersion::query()->find($this->versionId);

            if ($run === null || $version === null || $run->isAbandoned()) {
                return;
            }

            $error = $exception?->getMessage() ?? (string) __('Processing failed.');

            // Once embedded, a later step failing (summaries, folders) leaves
            // the document usable: searchable when published, reviewable when
            // not, with the error shown.
            $usable = RunStep::query()->where('run_id', $run->id)->where('step', RunStepType::Embed)->first()?->meta['settled'] ?? false;

            $usable
                ? app(LearnRunFinisher::class)->finish($run, $version, $error)
                : app(RunLedger::class)->fail($run, $error);
        });
    }
}
