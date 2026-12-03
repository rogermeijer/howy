<?php

namespace App\Console\Commands;

use App\Enums\EmailSource;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\JudgeCorrection;
use App\Jobs\Knowledge\LinkKnowledge;
use App\Jobs\Knowledge\ProcessDocumentVersion;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\InterpretEmail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Account;
use App\Models\Email;
use App\Models\Run;
use App\Services\Mail\Interpretation\EmailEligibility;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues what waits to be worked on again, for when the queue was emptied: by
 * a deployment that let it run dry, or a Redis that lost it. What is queued
 * still is left alone by its job: a run's work is done once.
 */
#[Signature('runs:resume')]
#[Description('Queue the runs and mail that wait to be worked on again')]
class ResumeRuns extends Command
{
    public function handle(EmailEligibility $eligibility): int
    {
        $queued = 0;

        Account::query()->each(function (Account $account) use ($eligibility, &$queued): void {
            Tenancy::for($account, function () use ($eligibility, &$queued): void {
                $runs = Run::query()
                    ->with(['email.mailbox', 'documentVersion'])
                    ->current()
                    ->where('status', RunStatus::Queued)
                    ->whereNull('worked_at')
                    ->get();

                foreach ($runs as $run) {
                    $queued += $this->resume($run, $eligibility) ? 1 : 0;
                }

                $unread = Email::query()
                    ->with('mailbox')
                    ->where('source', '!=', EmailSource::Import)
                    ->whereNull('skip_reason')
                    ->whereDoesntHave('runs')
                    ->get();

                foreach ($unread as $email) {
                    $queued += $this->read($email, $eligibility) ? 1 : 0;
                }
            });
        });

        $this->components->info("Queued {$queued}.");

        return self::SUCCESS;
    }

    private function resume(Run $run, EmailEligibility $eligibility): bool
    {
        if ($run->documentVersion !== null) {
            ProcessDocumentVersion::dispatch($run->documentVersion->id, $run->id);

            return true;
        }

        if ($run->kind === RunKind::Link) {
            LinkKnowledge::dispatch($run->id);

            return true;
        }

        if ($run->kind === RunKind::Correct) {
            JudgeCorrection::dispatch($run->id);

            return true;
        }

        if ($run->email === null) {
            return false;
        }

        match ($run->kind) {
            RunKind::Read => $this->read($run->email, $eligibility),
            RunKind::Answer => AnswerFromMail::dispatch($run->id),
            RunKind::Learn => LearnFromMail::dispatch($run->id),
        };

        return true;
    }

    /**
     * What Howy may do with the sender was decided on arrival and went with
     * the job that is gone: decided now, as it is now.
     */
    private function read(Email $email, EmailEligibility $eligibility): bool
    {
        if ($email->mailbox === null) {
            return false;
        }

        InterpretEmail::dispatch(
            $email->id,
            mode: $eligibility->role($email, $email->mailbox),
            access: $eligibility->access($email, $email->mailbox),
        );

        return true;
    }
}
