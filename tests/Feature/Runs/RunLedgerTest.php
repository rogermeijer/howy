<?php

namespace Tests\Feature\Runs;

use App\Enums\ConfirmationResolution;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\StepStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Runs\CurrentRun;
use App\Services\Runs\RunLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RunLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private RunLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create();
        $this->ledger = app(RunLedger::class);
    }

    /**
     * @param  list<RunStatus>  $children
     */
    #[DataProvider('trees')]
    public function test_a_run_stands_where_what_it_set_off_stands(array $children, RunStatus $expected): void
    {
        Tenancy::for($this->account, function () use ($children, $expected): void {
            $parent = Run::factory()->done()->create();

            foreach ($children as $status) {
                Run::factory()->childOf($parent)->create([
                    'kind' => RunKind::Learn,
                    'status' => $status,
                    'worked_at' => null,
                ]);
            }

            $this->ledger->settle($parent);

            $this->assertSame($expected, $parent->status);
            $this->assertSame(in_array($expected, [RunStatus::Done, RunStatus::Failed], true), $parent->finished_at !== null);
        });
    }

    /**
     * @return array<string, array{list<RunStatus>, RunStatus}>
     */
    public static function trees(): array
    {
        return [
            'nothing set off' => [[], RunStatus::Done],
            'all done' => [[RunStatus::Done, RunStatus::Done], RunStatus::Done],
            'one busy goes before all else' => [[RunStatus::Running, RunStatus::ActionRequired, RunStatus::Failed], RunStatus::Running],
            'one waiting to start is busy' => [[RunStatus::Queued, RunStatus::Done], RunStatus::Running],
            'a person goes before a failure' => [[RunStatus::ActionRequired, RunStatus::Failed, RunStatus::Done], RunStatus::ActionRequired],
            'a failure goes before done' => [[RunStatus::Failed, RunStatus::Done], RunStatus::Failed],
            'called off does not count' => [[RunStatus::Cancelled, RunStatus::Done], RunStatus::Done],
        ];
    }

    public function test_a_run_underway_does_not_look_at_what_it_set_off(): void
    {
        Tenancy::for($this->account, function (): void {
            $parent = Run::factory()->create(['status' => RunStatus::Running]);
            $child = $this->ledger->start(RunKind::Answer, RunTrigger::Mail, parent: $parent);
            $this->ledger->begin($child);
            $this->ledger->complete($child, RunOutcome::Answered);

            $this->assertSame(RunStatus::Running, $parent->refresh()->status);

            $this->ledger->complete($parent);
            $this->assertSame(RunStatus::Done, $parent->status);
            $this->assertSame(RunOutcome::Answered, $parent->outcome);
        });
    }

    public function test_the_last_of_two_to_finish_finishes_the_run_above_them(): void
    {
        Tenancy::for($this->account, function (): void {
            $parent = Run::factory()->done()->create();
            $first = $this->ledger->start(RunKind::Learn, RunTrigger::Attachment, parent: $parent);
            $second = $this->ledger->start(RunKind::Learn, RunTrigger::Attachment, parent: $parent);

            // Both loaded before either was done, as two workers would.
            $this->ledger->begin($first);
            $this->ledger->begin($second);
            $this->ledger->complete($first, RunOutcome::Duplicate);
            $this->assertSame(RunStatus::Running, $parent->refresh()->status);

            $this->ledger->complete($second, RunOutcome::Duplicate);
            $this->assertSame(RunStatus::Done, $parent->refresh()->status);
        });
    }

    public function test_a_confirmation_holds_the_run_and_those_above_it_until_someone_decides(): void
    {
        Tenancy::for($this->account, function (): void {
            $parent = Run::factory()->done()->create();
            $child = $this->ledger->start(RunKind::Learn, RunTrigger::Mail, parent: $parent);
            $this->ledger->begin($child);
            $this->ledger->wait($child, RunStepType::ConfirmStatements);
            $this->ledger->complete($child, RunOutcome::Added);

            $this->assertSame(RunStatus::ActionRequired, $child->status);
            $this->assertSame(RunStatus::ActionRequired, $parent->refresh()->status);

            $this->ledger->resolve($child, RunStepType::ConfirmStatements, ConfirmationResolution::Approved, outcome: RunOutcome::Published);

            $this->assertSame(RunStatus::Done, $child->status);
            $this->assertSame(RunStatus::Done, $parent->refresh()->status);
            $this->assertSame(RunOutcome::Published, $parent->outcome);

            // Something to confirm can come up later, and opens it again.
            $this->ledger->wait($child, RunStepType::ConfirmSenderRequest);
            $this->assertSame(RunStatus::ActionRequired, $parent->refresh()->status);
            $this->assertNull($parent->finished_at);
        });
    }

    public function test_a_replaced_run_lets_go_of_what_it_waited_for_and_counts_no_more(): void
    {
        Tenancy::for($this->account, function (): void {
            $parent = Run::factory()->done()->create();
            $child = $this->ledger->start(RunKind::Learn, RunTrigger::Mail, parent: $parent);
            $this->ledger->wait($child, RunStepType::ConfirmStatements);
            $this->ledger->complete($child, RunOutcome::Added);

            $this->ledger->supersede($child);

            $step = RunStep::query()->where('run_id', $child->id)->sole();
            $this->assertSame(StepStatus::Skipped, $step->status);
            $this->assertSame(ConfirmationResolution::Withdrawn, $step->resolution);
            $this->assertTrue($child->isAbandoned());
            $this->assertSame(RunStatus::Done, $parent->refresh()->status);
        });
    }

    public function test_one_run_at_a_time_works_on_a_version(): void
    {
        Tenancy::for($this->account, function (): void {
            $version = DocumentVersion::factory()->create();
            $this->ledger->start(RunKind::Learn, RunTrigger::Upload, version: $version);

            $this->expectException(UniqueConstraintViolationException::class);
            $this->ledger->start(RunKind::Learn, RunTrigger::Manual, version: $version);
        });
    }

    public function test_work_inside_other_work_hands_its_run_back(): void
    {
        Tenancy::for($this->account, function (): void {
            $outer = Run::factory()->create();
            $inner = Run::factory()->create();
            $current = app(CurrentRun::class);

            $current->during($outer, function () use ($current, $outer, $inner): void {
                try {
                    $current->during($inner, function () use ($current, $inner): void {
                        $this->assertSame($inner->id, $current->id());

                        throw new \RuntimeException('Went wrong.');
                    });
                } catch (\RuntimeException) {
                }

                $this->assertSame($outer->id, $current->id());
            });

            $this->assertNull($current->id());
        });
    }
}
