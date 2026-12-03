<?php

namespace App\Jobs\Mail;

use App\Facades\Tenancy;
use App\Jobs\Contracts\WorksOnRun;
use App\Jobs\Middleware\WithinRun;
use App\Models\Email;
use App\Models\Run;
use App\Services\Adoption\AdoptionTriggers;
use App\Services\Runs\RunLedger;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * The work of a run a mail set off: answering it, or learning from it. It
 * retries on its own, so the mail is never read again for it.
 */
abstract class MailRunJob implements ShouldQueue, TenantAware, WorksOnRun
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
    public array $backoff = [60, 300, 900];

    public function __construct(public int $runId)
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.mail_queue'));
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
        return Run::query()->with(['email.mailbox', 'parent.reading'])->find($this->runId);
    }

    protected function currentRun(): Run
    {
        return $this->run() ?? throw new RuntimeException('There is no run to work on.');
    }

    /**
     * What the mail sets off in the flow, once everything it set off itself
     * is through: documents aside, which can take a day.
     */
    protected function afterwards(Email $email, Run $run): void
    {
        $busy = Run::query()
            ->where('parent_id', $run->parent_id)
            ->where('email_id', $email->id)
            ->whereNull('worked_at')
            ->whereKeyNot($run->id)
            ->current()
            ->exists();

        if (! $busy) {
            app(AdoptionTriggers::class)->afterInterpretation($email);
        }
    }

    /**
     * Runs outside the job middleware, so it sets the tenant itself.
     */
    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function () use ($exception): void {
            $run = Run::query()->find($this->runId);

            if ($run !== null && ! $run->isAbandoned() && $run->worked_at === null) {
                app(RunLedger::class)->fail($run, $exception?->getMessage() ?? (string) __('Processing failed.'));
            }
        });
    }
}
