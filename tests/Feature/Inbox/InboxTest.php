<?php

namespace Tests\Feature\Inbox;

use App\Enums\EmailSkipReason;
use App\Enums\EntityOrigin;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * The inbox: one row per conversation, a thread, an upload or a run of its
 * own, with what Howy did with it, what it is about and what waits.
 */
class InboxTest extends TestCase
{
    use ReadsMail, RefreshDatabase;

    private Account $account;

    private User $admin;

    private Mailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'en']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->create());
    }

    public function test_a_thread_an_upload_and_a_run_of_its_own_are_each_one_row_newest_first(): void
    {
        [$learn, $reply, $version, $find] = Tenancy::for($this->account, function (): array {
            $this->travelTo('2026-11-01 09:00');
            $first = $this->mail('Closing days');
            $this->mailRead($first, RunOutcome::Added, statements: [['statement' => 'Closed on 5 December.']], answer: ['question' => 'How many days?', 'answer' => '25.']);
            $this->travelTo('2026-11-02 09:00');
            $reply = $this->mail('Re: Closing days', thread: $first->provider_thread_id);
            $this->mailRead($reply, RunOutcome::Answered);
            $this->travelTo('2026-11-03 09:00');
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $this->travelTo('2026-11-04 09:00');
            $find = Run::factory()->done()->create(['kind' => RunKind::Link, 'trigger' => RunTrigger::Entity, 'title' => 'Acme', 'outcome' => RunOutcome::Linked, 'entity_id' => Entity::factory()->create()->id]);

            $learn = Run::query()->where('kind', RunKind::Learn)->whereNotNull('email_id')->sole();

            return [$learn, $reply, $version, $find];
        });

        $this->actingAs($this->admin)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('inbox')
                ->has('conversations.data', 3)
                ->where('conversations.data.0.type', 'run')
                ->where('conversations.data.0.runId', $find->id)
                ->where('conversations.data.1.type', 'document')
                ->where('conversations.data.1.title', $version->document->title)
                ->where('conversations.data.1.waiting.step', __('Approval of the document'))
                ->where('conversations.data.2.type', 'thread')
                ->where('conversations.data.2.emailId', $reply->id)
                ->where('conversations.data.2.title', 'Closing days')
                ->where('conversations.data.2.count', 2)
                // What waits in an earlier mail of it stays in sight.
                ->where('conversations.data.2.waiting.runId', $learn->id)
                ->has('conversations.data.2.runs', 4)
                ->where('counts.waiting', 2)
                ->where('counts.failed', 0));
    }

    public function test_what_led_to_nothing_shows_only_when_asked(): void
    {
        Tenancy::for($this->account, function (): void {
            $this->mailRead($this->mail('Thanks!'), RunOutcome::NoAction);
            $this->mail('Newsletter')->forceFill(['skip_reason' => EmailSkipReason::Automated])->save();
            // Not read yet: there already.
            $this->mail('Just in');
        });

        $titles = fn (array $query): array => collect($this->actingAs($this->admin)->get(route('inbox', $query))->inertiaPage()['props']['conversations']['data'])->pluck('title')->sort()->values()->all();

        $this->assertSame(['Just in'], $titles([]));
        $this->assertSame(['Just in', 'Newsletter', 'Thanks!'], $titles(['all' => 1]));
    }

    public function test_it_filters_on_what_howy_did(): void
    {
        Tenancy::for($this->account, function (): void {
            $this->mailRead($this->mail('Closing days'), RunOutcome::Added, statements: [['statement' => 'Closed on 5 December.']]);
            $failed = $this->mailRead($this->mail('Broken'), RunOutcome::Answered)->run;
            $failed?->update(['status' => RunStatus::Failed, 'outcome' => null]);
            DocumentVersion::factory()->awaitingReview()->create();
        });

        $count = fn (array $query): int => count($this->actingAs($this->admin)->get(route('inbox', $query))->inertiaPage()['props']['conversations']['data']);

        $this->assertSame(3, $count([]));
        $this->assertSame(2, $count(['status' => 'action_required']));
        $this->assertSame(1, $count(['status' => 'failed']));
        $this->assertSame(1, $count(['kind' => 'learn', 'source' => 'mail']));
        $this->assertSame(1, $count(['source' => 'upload']));
        $this->assertSame(1, $count(['trigger' => 'upload']));
        $this->assertSame(0, $count(['source' => 'manual']));
    }

    public function test_each_row_says_what_it_is_about_and_filters_on_it(): void
    {
        $this->account->forceFill(['entity_awareness' => true])->save();

        $acme = Tenancy::for($this->account, function (): Entity {
            $acme = Entity::factory()->create(['name' => 'Acme']);
            $mail = $this->mail('Acme terms');
            $this->mailRead($mail, RunOutcome::Added, statements: [['statement' => 'Acme pays in 14 days.']]);
            app(EntityLinks::class)->link($acme, $mail, EntityOrigin::Manual, $this->admin);
            $this->travel(1)->minutes();
            $this->mailRead($this->mail('Office hours'), RunOutcome::Added, statements: [['statement' => 'Open at 9.']]);

            return $acme;
        });

        $this->actingAs($this->admin)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('entityAwareness', true)
                ->where('options.about.0.label', 'Acme')
                ->has('conversations.data', 2)
                ->where('conversations.data.0.title', 'Office hours')
                // Nothing in particular: the whole organisation.
                ->has('conversations.data.0.about', 0)
                ->where('conversations.data.1.about.0.name', 'Acme'));

        $titles = fn (array $query): array => collect($this->actingAs($this->admin)->get(route('inbox', $query))->inertiaPage()['props']['conversations']['data'])->pluck('title')->all();

        $this->assertSame(['Acme terms'], $titles(['about' => $acme->id]));
        $this->assertSame(['Office hours'], $titles(['about' => 'organisation']));

        // Switched off, there is nothing to choose.
        $this->account->forceFill(['entity_awareness' => false])->save();
        $this->actingAs($this->admin)->get(route('inbox'))->assertInertia(fn (Assert $page) => $page->has('options.about', 0));
    }

    public function test_a_run_says_for_whom_it_learned_and_which_names_wait(): void
    {
        $this->account->forceFill(['entity_awareness' => true])->save();

        $mail = Tenancy::for($this->account, function (): Email {
            $acme = Entity::factory()->create(['name' => 'Acme']);
            $mail = $this->mail('Terms');
            $this->mailRead($mail, RunOutcome::Added, statements: [
                ['statement' => 'Acme pays in 14 days.', 'verdict' => StatementVerdict::Exception],
                ['statement' => 'Invoices are paid in 30 days.'],
                ['statement' => 'Van Dijk starts in March.'],
                ['statement' => 'The office is closed on Fridays.', 'verdict' => StatementVerdict::Duplicate],
            ]);
            $statements = Statement::query()->orderBy('position')->get();
            app(EntityLinks::class)->link($acme, $statements[0], EntityOrigin::Manual, $this->admin);

            $mention = EntityMention::create(['run_id' => $statements[2]->run_id, 'mention' => 'Van Dijk', 'normalized_mention' => 'van dijk', 'new_name' => 'Van Dijk Bouw']);
            EntityMentionTarget::create(['entity_mention_id' => $mention->id, 'statement_id' => $statements[2]->id]);

            return $mail;
        });

        $this->actingAs($this->admin)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversations.data.0.runs.1.kind', 'learn')
                ->where('conversations.data.0.runs.1.claims.about', [['names' => ['Acme'], 'count' => 1], ['names' => ['Van Dijk?'], 'count' => 1]])
                ->where('conversations.data.0.runs.1.claims.organisation', 1)
                ->where('conversations.data.0.runs.1.claims.exceptions', 1)
                ->where('conversations.data.0.runs.1.claims.known', 1)
                ->where('conversations.data.0.unplaced', [['name' => 'Van Dijk', 'guess' => 'Van Dijk Bouw']]));

        $this->actingAs($this->admin)
            ->get(route('emails.show', $mail))
            ->assertInertia(fn (Assert $page) => $page
                ->where('unplaced.0.name', 'Van Dijk')
                ->where('messages.0.runs.1.claims.exceptions', 1));
    }

    public function test_everyone_in_the_account_sees_it(): void
    {
        Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create());
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1)->has('conversations.data.0.runs', 1));
    }

    public function test_another_accounts_conversations_do_not_exist_here(): void
    {
        $theirs = Tenancy::for($this->account, function (): Entity {
            $acme = Entity::factory()->create();
            $mail = $this->mail('Ours');
            $this->mailRead($mail, RunOutcome::Added, statements: [['statement' => 'Ours.']]);
            app(EntityLinks::class)->link($acme, $mail, EntityOrigin::Manual, $this->admin);
            DocumentVersion::factory()->awaitingReview()->create();

            return $acme;
        });

        $outsider = User::factory()->withAccount()->create();

        $this->actingAs($outsider)
            ->get(route('inbox', ['all' => 1]))
            ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0)->where('counts.waiting', 0));
        // Naming someone else's client finds nothing either.
        $this->actingAs($outsider)
            ->get(route('inbox', ['about' => $theirs->id]))
            ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    }

    private function mail(string $subject, ?string $thread = null): Email
    {
        return Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'subject' => $subject,
            'received_at' => now(),
            ...($thread === null ? [] : ['provider_thread_id' => $thread]),
        ]);
    }
}
