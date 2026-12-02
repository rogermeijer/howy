<?php

namespace Tests\Feature\Runs;

use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\ProcessDocumentVersion;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\InterpretEmail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\Answer;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ReadsMail;
use Tests\Support\Interpreted;
use Tests\TestCase;

class ActivityTest extends TestCase
{
    use ReadsMail, RefreshDatabase;

    private Account $account;

    private User $admin;

    private Email $email;

    private Interpreted $read;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'en']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        [$this->email, $this->read] = Tenancy::for($this->account, function (): array {
            $email = $this->mail('Closing days');

            return [$email, $this->mailRead($email, RunOutcome::Added, statements: [['statement' => 'The office is closed on 5 December.']], answer: ['question' => 'How many days?', 'answer' => '25.'])];
        });
    }

    public function test_it_lists_what_howy_did_with_what_each_set_off(): void
    {
        $version = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create());

        $this->actingAs($this->admin)
            ->get(route('activity.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('activity/index')
                ->has('runs.data', 2)
                ->where('runs.data.0.document.versionId', $version->id)
                ->where('runs.data.0.waitsFor', __('Approval of the document'))
                ->where('runs.data.1.email.id', $this->email->id)
                ->where('runs.data.1.status', 'action_required')
                ->has('runs.data.1.children', 2));
    }

    public function test_it_filters_and_leaves_out_what_led_to_nothing_unless_asked(): void
    {
        Tenancy::for($this->account, fn () => $this->mailRead($this->mail('Thanks!'), RunOutcome::NoAction));

        $count = fn (array $query): int => count($this->actingAs($this->admin)->get(route('activity.index', $query))->inertiaPage()['props']['runs']['data']);

        $this->assertSame(1, $count([]));
        $this->assertSame(2, $count(['all' => 1]));
        $this->assertSame(1, $count(['status' => 'done']));
        $this->assertSame(1, $count(['status' => 'action_required']));
        $this->assertSame(1, $count(['kind' => 'learn']));
        $this->assertSame(0, $count(['trigger' => 'upload']));
    }

    public function test_a_run_shows_its_whole_tree_and_what_it_cost(): void
    {
        $answer = Tenancy::for($this->account, function (): Run {
            $answer = Run::query()->where('kind', RunKind::Answer)->sole();
            AiUsageRecord::query()->create(['run_id' => $answer->id, 'step' => 'mail_answer', 'provider' => 'openai', 'model' => 'm', 'input_tokens' => 100, 'output_tokens' => 20, 'estimated_cost_micros' => 500]);

            return $answer;
        });

        // From any run of the tree.
        $this->actingAs($this->admin)
            ->get(route('activity.show', $answer))
            ->assertInertia(fn (Assert $page) => $page
                ->component('activity/show')
                ->where('currentId', $answer->id)
                ->where('root.id', $this->read->run?->id)
                ->has('children', 2)
                ->where('cost.tokens', 120)
                ->where('cost.costMicros', 500));
    }

    public function test_every_kind_of_run_can_be_run_again(): void
    {
        Queue::fake();
        [$read, $answer, $learn, $document] = Tenancy::for($this->account, fn (): array => [
            Run::query()->where('kind', RunKind::Read)->sole(),
            Run::query()->where('kind', RunKind::Answer)->sole(),
            Run::query()->where('kind', RunKind::Learn)->sole(),
            DocumentVersion::factory()->awaitingReview()->create()->currentRun()->sole(),
        ]);

        foreach ([$read, $answer, $learn, $document] as $run) {
            $this->actingAs($this->admin)->post(route('activity.rerun', $run))->assertRedirect();
        }

        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job): bool => $job->emailId === $this->email->id && $job->force && $job->userId === $this->admin->id);
        Queue::assertPushed(AnswerFromMail::class, 1);
        Queue::assertPushed(LearnFromMail::class, 1);
        Queue::assertPushed(ProcessDocumentVersion::class, 1);

        Tenancy::for($this->account, function () use ($answer, $learn, $document): void {
            // The old run stays, the new one says who asked and what it replaces.
            $this->assertTrue($answer->refresh()->isSuperseded());
            $again = Run::query()->where('previous_run_id', $answer->id)->sole();
            $this->assertSame([RunTrigger::Manual, $this->admin->id, $answer->parent_id], [$again->trigger, $again->triggered_by_user_id, $again->parent_id]);
            $this->assertSame('How many days?', Answer::query()->where('run_id', $again->id)->sole()->question);

            // What was proposed can still be decided on until something takes its place.
            $this->assertFalse($learn->refresh()->isSuperseded());
            $this->assertSame(1, Run::query()->where('previous_run_id', $learn->id)->sole()->statements()->count());

            $this->assertTrue($document->refresh()->isSuperseded());
        });
    }

    public function test_a_run_underway_or_replaced_is_not_run_again(): void
    {
        Queue::fake();
        $busy = Tenancy::for($this->account, fn () => DocumentVersion::factory()->create());
        $run = Tenancy::for($this->account, fn () => Run::factory()->learning($busy)->create(['status' => RunStatus::Running]));
        $replaced = Tenancy::for($this->account, fn () => Run::factory()->reading($this->email)->done()->create(['superseded_at' => now()]));

        $this->actingAs($this->admin)->post(route('activity.rerun', $run))->assertStatus(409);
        $this->actingAs($this->admin)->post(route('activity.rerun', $replaced))->assertStatus(409);
        Queue::assertNotPushed(InterpretEmail::class);
        Queue::assertNotPushed(ProcessDocumentVersion::class);
    }

    public function test_only_administrators_see_and_rerun(): void
    {
        Queue::fake();
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)->get(route('activity.index'))->assertForbidden();
        $this->actingAs($member)->get(route('activity.show', $this->read->run?->id))->assertForbidden();
        $this->actingAs($member)->post(route('activity.rerun', $this->read->run?->id))->assertForbidden();
        Queue::assertNotPushed(InterpretEmail::class);
        Queue::assertNotPushed(ProcessDocumentVersion::class);

        // On the mail itself everyone sees what Howy did.
        $this->actingAs($member)
            ->get(route('emails.show', $this->email))
            ->assertInertia(fn (Assert $page) => $page->has('messages.0.interpretation.runs', 3));
    }

    public function test_another_accounts_runs_do_not_exist_here(): void
    {
        Queue::fake();
        $outsider = User::factory()->withAccount()->create();

        $this->actingAs($outsider)
            ->get(route('activity.index', ['all' => 1]))
            ->assertInertia(fn (Assert $page) => $page->has('runs.data', 0));
        $this->actingAs($outsider)->get(route('activity.show', $this->read->run?->id))->assertNotFound();
        $this->actingAs($outsider)->post(route('activity.rerun', $this->read->run?->id))->assertNotFound();
        Queue::assertNotPushed(InterpretEmail::class);
        Queue::assertNotPushed(ProcessDocumentVersion::class);
    }

    public function test_a_document_shows_every_time_it_was_processed_and_not_anyone_elses(): void
    {
        Queue::fake();
        $version = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create());
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $version->document_id))->assertRedirect();

        $this->actingAs($this->admin)
            ->get(route('knowledge.documents.show', $version->document_id))
            ->assertInertia(fn (Assert $page) => $page
                ->has('runs', 2)
                ->where('runs.0.isCurrent', true)
                ->where('runs.0.trigger', 'manual')
                ->where('runs.1.isCurrent', false));

        $this->actingAs(User::factory()->withAccount()->create())
            ->get(route('knowledge.documents.show', $version->document_id))
            ->assertNotFound();
    }

    private function mail(string $subject): Email
    {
        return Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'subject' => $subject]);
    }
}
