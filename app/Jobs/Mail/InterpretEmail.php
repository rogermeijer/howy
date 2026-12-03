<?php

namespace App\Jobs\Mail;

use App\Enums\InterpretationMode;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Enums\SenderAccess;
use App\Facades\Tenancy;
use App\Models\Email;
use App\Models\Run;
use App\Models\User;
use App\Services\Adoption\AdoptionTriggers;
use App\Services\Mail\Interpretation\EmailEligibility;
use App\Services\Mail\Interpretation\EmailInterpreter;
use App\Services\Mail\ThreadContext;
use App\Services\Runs\RunLedger;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Reads one mail addressed to a mailbox. Carries the email id, never the
 * model: SerializesModels would re-fetch it before the tenant context exists.
 *
 * Waiting costs no attempts: for the same mail in another mailbox, or for an
 * earlier mail of its thread. So it is retried for a while, not a number of
 * times, and only what goes wrong is counted.
 */
class InterpretEmail implements ShouldQueue, TenantAware
{
    use InteractsWithTenancy {
        middleware as tenancyMiddleware;
    }
    use Queueable;

    /** Until retryUntil(). */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /** The Message-ID, so one mail reaching two mailboxes is read one at a time. */
    public string $messageKey;

    /** Not promoted: jobs queued before these existed carry none. */
    public ?InterpretationMode $mode = null;

    public ?SenderAccess $access = null;

    public ?int $userId = null;

    /**
     * @param  bool  $force  read it again even if it was done before
     * @param  InterpretationMode|null  $mode  the role the mailbox has in it
     * @param  SenderAccess|null  $access  what Howy may do with its sender, as it was when it arrived
     * @param  int|null  $userId  who asked to read it again
     */
    public function __construct(public int $emailId, public bool $force = false, ?InterpretationMode $mode = null, ?SenderAccess $access = null, ?int $userId = null)
    {
        $this->mode = $mode;
        $this->access = $access;
        $this->userId = $userId;
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.mail_queue'));
        $this->messageKey = sha1((string) (Email::query()->whereKey($emailId)->value('message_id_header') ?? "email-{$emailId}"));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            ...$this->tenancyMiddleware(),
            (new WithoutOverlapping("mail-read:{$this->tenantAccountId}:{$this->messageKey}"))->releaseAfter(30)->expireAfter($this->timeout + 60),
        ];
    }

    public function handle(EmailInterpreter $interpreter, EmailEligibility $eligibility, ThreadContext $thread, AdoptionTriggers $triggers): void
    {
        $email = Email::query()->with(['mailbox', 'readRun.reading'])->find($this->emailId);

        if ($email === null) {
            return;
        }

        $read = $email->readRun;

        // A redelivered job leaves a mail that was read, or left alone, alone.
        if (! $this->force && ($email->skip_reason !== null || $read?->worked_at !== null || $read?->status === RunStatus::Failed)) {
            return;
        }

        // In the order they were written: a mail is read with what came of the
        // ones before it. On the sync queue there is no later.
        if (! $this->force && $this->job !== null && ! $this->job instanceof SyncJob && $thread->isWaitingFor($email)) {
            $this->release(30);

            return;
        }

        // Read by hand, a mail is read as it was before, or like an imported one.
        $run = $interpreter->interpret(
            $email,
            $this->mode ?? $read?->reading->mode ?? $eligibility->role($email, $email->mailbox),
            $this->access ?? $read?->reading->sender_access ?? SenderAccess::LearnAndAnswer,
            $this->force ? RunTrigger::Manual : RunTrigger::Mail,
            $this->userId === null ? null : User::query()->find($this->userId),
        );

        // What the mail sets off in the flow: a colleague's first mail brings
        // the welcome. A run it set off does this once it is done.
        if ($run === null || ! $run->currentChildren()->whereNotNull('email_id')->exists()) {
            $triggers->afterInterpretation($email);
        }
    }

    /**
     * Runs outside the job middleware, so it sets the tenant itself.
     */
    public function failed(?Throwable $exception): void
    {
        Tenancy::for($this->tenantAccountId, function () use ($exception): void {
            $run = Run::query()->where('email_id', $this->emailId)->where('kind', RunKind::Read)->current()->latest('id')->first();

            // Read: what failed is something it set off, which says so itself.
            if ($run !== null && $run->worked_at === null) {
                app(RunLedger::class)->fail($run, $exception?->getMessage() ?? (string) __('Processing failed.'));
            }
        });
    }
}
