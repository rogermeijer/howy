<?php

namespace Tests\Feature\Runs;

use App\Enums\AttachmentDecision;
use App\Enums\OutboundMailStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\StepStatus;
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
use App\Models\EmailAttachment;
use App\Models\EmailReading;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\RunStep;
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
        $this->actingAs(User::factory()->withAccount($this->account)->superAdmin()->create())
            ->get(route('activity.show', $answer))
            ->assertInertia(fn (Assert $page) => $page
                ->component('activity/show')
                ->where('currentId', $answer->id)
                ->where('root.id', $this->read->run?->id)
                ->has('children', 2)
                ->where('cost.tokens', 120)
                ->where('cost.costMicros', 500));
    }

    public function test_a_run_shows_what_it_decided_on_what_grounds_and_what_came_of_it(): void
    {
        [$read, $superseded] = Tenancy::for($this->account, function (): array {
            $read = Run::query()->where('kind', RunKind::Read)->sole();
            $read->reading?->update([
                'reasoning' => 'Asks and tells.',
                'decisions' => [['action' => 'answer', 'taken' => true, 'reason' => 'asked_to_howy']],
            ]);
            EmailAttachment::factory()->create(['email_id' => $this->email->id, 'position' => 0, 'decision' => AttachmentDecision::Ignored, 'reason' => 'An invoice.']);
            $this->email->forceFill(['attachments' => [['filename' => 'invoice.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'attachment_id' => 'a', 'part_id' => null]]])->save();

            $source = fn (int $section): array => ['type' => 'document', 'id' => 1, 'title' => 'Handbook', 'section_id' => $section, 'heading_path' => null, 'page' => null];
            $answer = Answer::query()->sole();
            $answer->update(['reasoning' => 'The handbook says it.', 'confidence' => 0.9, 'citations' => [$source(1)], 'considered' => [$source(1), $source(2)]]);
            OutboundMail::factory()->create(['run_id' => $answer->run_id, 'email_id' => $this->email->id, 'status' => OutboundMailStatus::Sent, 'text' => 'You have 25 days.']);

            foreach ([100, 200] as $tokens) {
                AiUsageRecord::query()->create(['run_id' => $answer->run_id, 'step' => 'search', 'provider' => 'openai', 'model' => 'm', 'input_tokens' => $tokens]);
            }

            $superseded = Run::factory()->reading($this->email)->done()->create(['superseded_at' => now()]);
            EmailReading::factory()->for($superseded)->create(['email_id' => $this->email->id, 'reasoning' => 'An earlier reading.']);

            return [$read, $superseded];
        });

        $this->actingAs($this->admin)
            ->get(route('activity.show', $read))
            ->assertInertia(fn (Assert $page) => $page
                ->where('root.details.reading.reasoning', 'Asks and tells.')
                ->where('root.details.reading.decisions.0.reasonLabel', __('A question to Howy.'))
                ->where('root.details.reading.attachments.0.filename', 'invoice.pdf')
                ->where('root.details.reading.attachments.0.reason', 'An invoice.')
                ->where('children.0.details.answer.reasoning', 'The handbook says it.')
                ->where('children.0.details.answer.citations.0.sectionId', 1)
                ->has('children.0.details.answer.leftOut', 1)
                ->where('children.0.details.answer.leftOut.0.sectionId', 2)
                ->where('children.0.details.reply.text', 'You have 25 days.')
                ->where('children.1.details.statements.0.statement', 'The office is closed on 5 December.')
                // Each run shows its own reading, not the one that stands.
                ->where('earlier.0.id', $superseded->id)
                ->where('earlier.0.details.reading.reasoning', 'An earlier reading.')
                ->has('earlier.0.details.reading.attachments', 0));
    }

    public function test_only_super_admins_see_anything_of_the_ai_behind_a_run(): void
    {
        $answer = Tenancy::for($this->account, function (): Run {
            $answer = Run::query()->where('kind', RunKind::Answer)->sole();
            $answer->update(['status' => RunStatus::Failed, 'error' => 'Application rate limited by AI provider [openai].']);
            RunStep::factory()->for($answer)->create(['step' => RunStepType::Answer, 'status' => StepStatus::Failed, 'error' => 'Application rate limited by AI provider [openai].']);
            RunStep::factory()->for($answer)->create(['step' => RunStepType::Embed, 'status' => StepStatus::Skipped, 'meta' => ['reason' => 'No AI provider configured.']]);

            foreach ([100, 200] as $tokens) {
                AiUsageRecord::query()->create(['run_id' => $answer->id, 'step' => 'search', 'provider' => 'openai', 'model' => 'm', 'input_tokens' => $tokens]);
            }

            return $answer;
        });

        $this->actingAs($this->admin)
            ->get(route('activity.show', $answer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cost', null)
                ->has('children.0.details.calls', 0)
                ->where('children.0.error', __('Processing failed.'))
                ->where('children.0.steps.0.error', __('Processing failed.'))
                ->missing('children.0.steps.1.meta.reason'));

        $this->actingAs($this->admin)
            ->get(route('emails.show', $this->email))
            ->assertInertia(fn (Assert $page) => $page->where('messages.0.runs.1.error', __('Processing failed.')));

        $this->actingAs(User::factory()->withAccount($this->account)->superAdmin()->create())
            ->get(route('activity.show', $answer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cost.calls', 2)
                ->has('children.0.details.calls', 1)
                ->where('children.0.details.calls.0.calls', 2)
                ->where('children.0.details.calls.0.inputTokens', 300)
                ->where('children.0.details.calls.0.id', null)
                ->where('children.0.error', 'Application rate limited by AI provider [openai].')
                ->where('children.0.steps.1.meta.reason', 'No AI provider configured.'));
    }

    public function test_a_documents_run_shows_what_was_found_and_what_it_contradicts(): void
    {
        $version = Tenancy::for($this->account, function (): DocumentVersion {
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $known = KnowledgeFact::factory()->create(['statement' => 'The office opens at 8.']);
            KnowledgeFact::factory()->create([
                'document_id' => $version->document_id,
                'document_version_id' => $version->id,
                'statement' => 'The office opens at 9.',
                'review_verdict' => 'conflict',
                'related_fact_id' => $known->id,
                'review_explanation' => 'Another time.',
            ]);

            return $version;
        });

        $this->actingAs($this->admin)
            ->get(route('activity.show', Tenancy::for($this->account, fn () => $version->currentRun()->sole())))
            ->assertInertia(fn (Assert $page) => $page
                ->where('root.details.document.facts', 1)
                ->where('root.details.document.conflicts.0.existing', 'The office opens at 8.')
                ->where('root.details.document.conflicts.0.explanation', 'Another time.')
                ->where('root.details.reading', null));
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
            ->assertInertia(fn (Assert $page) => $page->has('messages.0.runs', 3));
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
