<?php

namespace App\Console\Commands;

use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\OutboundMail;
use App\Services\Mail\SentMails;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * One-off: replies Howy sent before they were kept as emails of their thread.
 * Made from the mail log, without asking Gmail. Safe to run again.
 */
#[Signature('emails:store-sent')]
#[Description('Keep the replies Howy sent before as emails of their thread')]
class StoreSentMails extends Command
{
    public function handle(SentMails $sent): int
    {
        $count = 0;

        Account::query()->each(function (Account $account) use ($sent, &$count): void {
            Tenancy::for($account, function () use ($sent, &$count): void {
                OutboundMail::query()
                    ->with('mailbox')
                    ->whereIn('kind', array_filter(OutboundMailKind::cases(), fn (OutboundMailKind $kind): bool => $kind->isReply()))
                    ->where('status', OutboundMailStatus::Sent)
                    ->whereDoesntHave('sentEmail')
                    ->eachById(function (OutboundMail $mail) use ($sent, &$count): void {
                        $count += $sent->store($mail) !== null ? 1 : 0;
                    });
            });
        });

        $this->components->info("Kept {$count} replies as emails.");

        return self::SUCCESS;
    }
}
