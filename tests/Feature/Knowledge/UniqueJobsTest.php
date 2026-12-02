<?php

namespace Tests\Feature\Knowledge;

use App\Facades\Tenancy;
use App\Jobs\Concerns\DispatchesOnCommit;
use App\Jobs\Knowledge\RefreshEntitySummaries;
use App\Models\Account;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A unique job takes its lock the moment it is dispatched. With the cache in
 * the database a lock that is taken is a failed insert, and on PostgreSQL that
 * ends the transaction it happens in: approving something about two facts of
 * one client failed on it. So a lock is never taken inside one.
 */
class UniqueJobsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_lock_is_taken_once_everything_is_committed(): void
    {
        Queue::fake();
        $account = Account::factory()->create();

        Tenancy::for($account, function (): void {
            $key = UniqueLock::getKey(new RefreshEntitySummaries);

            DB::transaction(function () use ($key): void {
                RefreshEntitySummaries::dispatchOnCommit();
                RefreshEntitySummaries::dispatchOnCommit();

                $this->assertFalse(Cache::lock($key)->isLocked());
            });

            $this->assertTrue(Cache::lock($key)->isLocked());
        });

        Queue::assertPushed(RefreshEntitySummaries::class, 1);
    }

    public function test_what_is_rolled_back_takes_no_lock(): void
    {
        Queue::fake();
        $account = Account::factory()->create();

        Tenancy::for($account, function (): void {
            DB::beginTransaction();
            RefreshEntitySummaries::dispatchOnCommit();
            DB::rollBack();

            $this->assertFalse(Cache::lock(UniqueLock::getKey(new RefreshEntitySummaries))->isLocked());
        });

        Queue::assertNothingPushed();
    }

    public function test_it_is_for_the_account_it_was_asked_for(): void
    {
        Queue::fake();
        $account = Account::factory()->create();

        DB::transaction(function () use ($account): void {
            Tenancy::for($account, fn () => RefreshEntitySummaries::dispatchOnCommit());
        });

        Queue::assertPushed(RefreshEntitySummaries::class, fn (RefreshEntitySummaries $job): bool => $job->uniqueId() === (string) $account->id);
    }

    public function test_every_unique_job_is_dispatched_that_way(): void
    {
        $jobs = [];

        foreach (Finder::create()->files()->in(app_path('Jobs'))->name('*.php') as $file) {
            $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (is_subclass_of($class, ShouldBeUnique::class)) {
                $this->assertContains(DispatchesOnCommit::class, class_uses($class) ?: [], $class);
                $jobs[] = class_basename($class);
            }
        }

        $this->assertNotEmpty($jobs);

        foreach (Finder::create()->files()->in([app_path(), base_path('routes')])->name('*.php') as $file) {
            foreach ($jobs as $job) {
                $this->assertDoesNotMatchRegularExpression("/\\b{$job}::dispatch(If|Unless|Sync|AfterResponse)?\\(|new {$job}\\b/", $file->getContents(), Str::after($file->getPathname(), base_path().'/'));
            }
        }
    }
}
