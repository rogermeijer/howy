<?php

namespace App\Console\Commands;

use App\Enums\FingerprintUse;
use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Enums\RunStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Email;
use App\Models\OutboundMail;
use App\Services\Mail\MailFingerprints;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Remembers what was read before fingerprints existed, so a forward or reply
 * of a mail interpreted earlier is recognised too. Safe to rerun: what is
 * known stays where it was first read.
 */
#[Signature('emails:fingerprint')]
#[Description('Fingerprint every interpreted email and every reply Howy sent')]
class FingerprintEmails extends Command
{
    public function handle(MailFingerprints $fingerprints): int
    {
        $count = 0;

        Account::query()->each(function (Account $account) use ($fingerprints, &$count): void {
            Tenancy::for($account, function () use ($fingerprints, &$count): void {
                Email::query()->with('readRun')->oldest('received_at')->oldest('id')->chunkById(200, function ($emails) use ($fingerprints, &$count): void {
                    foreach ($emails as $email) {
                        $text = (string) ($email->content_text ?? $email->body_text ?? '');
                        $email->forceFill(['content_hash' => $email->content_text === null ? null : MailFingerprints::hash($email->content_text)])->save();

                        if ($email->readRun?->worked_at !== null && $email->readRun->status !== RunStatus::Failed) {
                            $fingerprints->record($email, $text, FingerprintUse::Read);
                            $count++;
                        }

                        $replies = OutboundMail::query()
                            ->where('email_id', $email->id)
                            ->whereIn('kind', [OutboundMailKind::Answer, OutboundMailKind::NotFound, OutboundMailKind::Conflict])
                            ->where('status', OutboundMailStatus::Sent)
                            ->get();

                        foreach ($replies as $reply) {
                            $fingerprints->record($email, $reply->text, FingerprintUse::Reply);
                        }
                    }
                });
            });
        });

        $this->components->info("Fingerprinted {$count} emails.");

        return self::SUCCESS;
    }
}
