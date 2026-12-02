<?php

namespace App\Console\Commands;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use App\Services\Knowledge\Review\DocumentFit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Writes what an account's knowledge base is about, for knowledge bases from
 * before Howy kept that, and judges what waits for approval by it.
 */
#[Signature('knowledge:profile {account : Account id} {--judge : Also judge the documents that wait for approval}')]
#[Description('Write what a knowledge base is about, from what was approved into it')]
class RefreshKnowledgeProfileCommand extends Command
{
    public function handle(KnowledgeProfileWriter $profiles, DocumentFit $fit): int
    {
        $account = Account::query()->findOrFail((int) $this->argument('account'));

        return Tenancy::for($account, function () use ($profiles, $fit): int {
            $changed = $profiles->refresh();
            $this->line($profiles->text() ?? 'Nothing approved yet.');

            if ($changed || $this->option('judge')) {
                $this->components->info($fit->judgeWaiting().' waiting documents judged.');
            }

            return self::SUCCESS;
        });
    }
}
