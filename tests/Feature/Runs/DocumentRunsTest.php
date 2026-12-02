<?php

namespace Tests\Feature\Runs;

use App\Enums\ProcessingStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\StepStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\BuildDocumentStructure;
use App\Jobs\Knowledge\CollectEnrichmentBatch;
use App\Jobs\Knowledge\EmbedChunks;
use App\Jobs\Knowledge\ProcessDocumentVersion;
use App\Models\Account;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\User;
use App\Services\Knowledge\DocumentIntake;
use App\Services\Knowledge\Review\ApprovalQueue;
use App\Services\Knowledge\Review\DocumentReview;
use App\Services\Runs\DocumentRuns;
use App\Services\Runs\LearnRunFinisher;
use App\Services\Runs\RunLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * The runs a document version is processed in.
 */
class DocumentRunsTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->account = Account::factory()->create();
    }

    public function test_processing_again_is_a_new_run_under_the_same_mail_and_the_old_one_stays(): void
    {
        Queue::fake();

        Tenancy::for($this->account, function (): void {
            $mail = Run::factory()->done()->create();
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $first = $version->currentRun()->sole();
            $first->update(['parent_id' => $mail->id, 'root_id' => $mail->id]);

            $second = app(DocumentRuns::class)->start($version, RunTrigger::Manual);

            $this->assertSame($first->id, $second->previous_run_id);
            $this->assertSame($mail->id, $second->parent_id);
            $this->assertTrue($first->refresh()->isSuperseded());
            $this->assertSame($second->id, $version->currentRun()->sole()->id);
            $this->assertSame(ProcessingStatus::Queued, $version->fresh()?->displayStatus());
            // What it waited for is off the list, its steps are kept.
            $this->assertSame(StepStatus::Skipped, RunStep::query()->where('run_id', $first->id)->sole()->status);
            $this->assertSame(RunStatus::Running, $mail->refresh()->status);

            Queue::assertPushed(ProcessDocumentVersion::class, fn (ProcessDocumentVersion $job): bool => $job->runId === $second->id);
        });
    }

    public function test_a_step_of_a_replaced_run_does_nothing(): void
    {
        Queue::fake();

        Tenancy::for($this->account, function (): void {
            $version = DocumentVersion::factory()->status(ProcessingStatus::Extracting)->create(['approved_at' => null]);
            $old = $version->currentRun()->sole();
            app(DocumentRuns::class)->start($version, RunTrigger::Manual);

            // There is nothing to build on: it would fail, if it ran.
            (new BuildDocumentStructure($version->id, $old->id))->middleware();
            dispatch_sync(new BuildDocumentStructure($version->id, $old->id));

            $this->assertFalse(RunStep::query()->where('run_id', $old->id)->where('step', RunStepType::Structure)->exists());
        });
    }

    public function test_a_batch_of_a_replaced_run_is_not_collected(): void
    {
        Queue::fake();

        [$version, $old] = Tenancy::for($this->account, function (): array {
            $version = DocumentVersion::factory()->status(ProcessingStatus::Enriching)->create(['approved_at' => null]);
            $old = $version->currentRun()->sole();
            RunStep::query()->where('run_id', $old->id)->sole()->update(['provider_batch_id' => 'batch_1']);

            return [$version, $old];
        });

        $this->artisan('knowledge:poll-batches')->assertSuccessful();
        Queue::assertPushed(CollectEnrichmentBatch::class, fn (CollectEnrichmentBatch $job): bool => $job->runId === $old->id);

        Tenancy::for($this->account, fn () => app(DocumentRuns::class)->start($version, RunTrigger::Manual));
        $this->artisan('knowledge:poll-batches')->assertSuccessful();

        Queue::assertPushed(CollectEnrichmentBatch::class, 1);
        $this->assertSame(StepStatus::Skipped, Tenancy::for($this->account, fn () => RunStep::query()->where('run_id', $old->id)->sole()->status));
    }

    public function test_a_failure_before_its_content_is_usable_fails_the_run_and_after_it_does_not(): void
    {
        Tenancy::for($this->account, function (): void {
            $early = DocumentVersion::factory()->status(ProcessingStatus::Extracting)->create(['approved_at' => null]);
            (new EmbedChunks($early->id, $early->currentRun?->id))->failed(new RuntimeException('Broken.'));

            $run = $early->currentRun()->sole();
            $this->assertSame([RunStatus::Failed, 'Broken.'], [$run->status, $run->error]);
            $this->assertSame(ProcessingStatus::Failed, $early->fresh()?->displayStatus());

            $late = DocumentVersion::factory()->status(ProcessingStatus::Embedding)->create(['approved_at' => null]);
            RunStep::query()->where('run_id', $late->currentRun?->id)->sole()->update(['meta' => ['settled' => true]]);
            (new EmbedChunks($late->id, $late->currentRun?->id))->failed(new RuntimeException('No summaries.'));

            $run = $late->currentRun()->sole();
            $this->assertSame([RunStatus::ActionRequired, 'No summaries.'], [$run->status, $run->error]);
            $this->assertTrue($late->fresh()?->awaitsApproval());
        });
    }

    public function test_a_published_version_that_is_processed_again_waits_for_nobody(): void
    {
        Tenancy::for($this->account, function (): void {
            $version = DocumentVersion::factory()->status(ProcessingStatus::Enriching)->create();
            $run = $version->currentRun()->sole();

            app(LearnRunFinisher::class)->finish($run, $version);

            $this->assertSame([RunStatus::Done, RunOutcome::Published], [$run->status, $run->outcome]);
        });
    }

    public function test_a_version_removed_on_the_way_calls_its_run_off(): void
    {
        Tenancy::for($this->account, function (): void {
            $version = DocumentVersion::factory()->status(ProcessingStatus::Structuring)->create(['approved_at' => null]);
            $run = $version->currentRun()->sole();
            $version->document->delete();

            dispatch_sync(new EmbedChunks($version->id, $run->id));

            $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
        });
    }

    public function test_removing_a_document_takes_it_off_the_approvals(): void
    {
        Tenancy::for($this->account, function (): void {
            $mail = Run::factory()->done()->create();
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $run = $version->currentRun()->sole();
            $run->update(['parent_id' => $mail->id, 'root_id' => $mail->id]);
            app(RunLedger::class)->settle($run);
            $this->assertSame(1, app(ApprovalQueue::class)->count());

            app(DocumentIntake::class)->delete($version->document, keepFacts: false);

            $this->assertSame(0, app(ApprovalQueue::class)->count());
            $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
            $this->assertSame(RunStatus::Done, $mail->refresh()->status);
        });
    }

    public function test_turning_a_version_down_keeps_what_was_done_with_it(): void
    {
        $admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function () use ($admin): void {
            $version = DocumentVersion::factory()->awaitingReview()->create();
            app(DocumentReview::class)->reject($version, $admin);

            $run = $version->currentRun()->sole();
            $this->assertSame([RunStatus::Done, RunOutcome::Rejected], [$run->status, $run->outcome]);

            $step = $run->steps()->sole();
            $this->assertSame($admin->id, $step->resolved_by_user_id);
            $this->assertTrue($version->fresh()?->isRejected());
        });
    }
}
