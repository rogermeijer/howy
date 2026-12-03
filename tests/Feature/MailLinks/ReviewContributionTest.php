<?php

namespace Tests\Feature\MailLinks;

use App\Enums\MailLinkPurpose;
use App\Enums\RunOutcome;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Review\ApprovalQueue;
use App\Services\Mail\Interpretation\StatementReview;
use App\Services\Mail\MailLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ReadsMail;
use Tests\Support\Interpreted;
use Tests\TestCase;

/**
 * What Howy took from a mail, looked over by its sender from the button in
 * Saved! (04), and what an admin sees of it.
 */
class ReviewContributionTest extends TestCase
{
    use ReadsMail, RefreshDatabase;

    private Account $account;

    private Email $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->email = Tenancy::for($this->account, function (): Email {
            $email = Email::factory()->create([
                'mailbox_id' => Mailbox::factory()->create(['email_address' => 'howy@noordkade.nl'])->id,
                'from_email' => 'anna@noordkade.nl',
                'subject' => 'Afspraken thuiswerken',
            ]);

            $this->mailRead($email, RunOutcome::Added, statements: [
                ['statement' => 'Thuiswerken mag drie dagen per week.'],
                ['statement' => 'Het kantoor is open van 8 tot 18 uur.', 'review' => StatementReviewStatus::Approved],
                ['statement' => 'Parkeren kan in garage Noord.'],
                ['statement' => 'De lunch begint om half een.', 'verdict' => StatementVerdict::Duplicate, 'review' => null],
            ]);

            return $email;
        });
    }

    public function test_the_page_shows_what_howy_took_from_the_mail(): void
    {
        $this->get(route('mail-links.review.show', $this->token()))
            ->assertInertia(fn (Assert $page) => $page
                ->component('mail-links/review')
                ->where('subject', 'Afspraken thuiswerken')
                ->where('locale', 'nl')
                ->has('statements', 3)
                ->where('statements.0.review', 'pending')
                ->where('statements.1.review', 'approved'));
    }

    public function test_an_exception_is_something_new_like_any_other(): void
    {
        Tenancy::for($this->account, fn () => Statement::query()->whereKey($this->id(0))->update(['verdict' => StatementVerdict::Exception]));

        $this->get(route('mail-links.review.show', $this->token()))
            ->assertInertia(fn (Assert $page) => $page->has('statements', 3)->where('statements.0.id', $this->id(0)));

        $this->post(route('mail-links.review.store', $this->token()), ['requests' => [$this->id(0) => ['choice' => 'withdraw']]]);

        Tenancy::for($this->account, fn () => $this->assertSame(StatementReviewStatus::Rejected, Statement::query()->findOrFail($this->id(0))->review));
    }

    public function test_a_point_still_waiting_is_taken_out_one_already_in_waits_for_an_admin(): void
    {
        $this->post(route('mail-links.review.store', $this->token()), [
            'requests' => [
                $this->id(0) => ['choice' => 'withdraw'],
                $this->id(1) => ['choice' => 'correct', 'correction' => 'Het kantoor sluit om 17 uur.'],
                $this->id(2) => ['choice' => 'keep'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $interpretation = $this->interpretation();
        $statements = $interpretation->statements ?? [];

        // Taken back while it waited: out at once, by the sender, nothing left to do.
        $this->assertSame('rejected', $statements[0]['review']);
        $this->assertTrue($statements[0]['by_sender'] ?? false);
        $this->assertNull($statements[0]['reviewed_by']);
        // Already in the knowledge base: the request waits for an admin.
        $this->assertSame('approved', $statements[1]['review']);
        $this->assertSame('pending', $statements[2]['review']);
        $this->assertSame(
            [['withdraw', null, true], ['correct', 'Het kantoor sluit om 17 uur.', false], [null, null, false]],
            array_map(fn (Statement $statement): array => [$statement->sender_choice, $statement->sender_correction, $statement->sender_handled_at !== null], array_slice($interpretation->statementModels, 0, 3)),
        );
        $this->assertTrue($interpretation->needs_review);
    }

    public function test_an_admin_sees_the_request_and_marks_it_done(): void
    {
        $admin = User::factory()->withAccount($this->account)->create();
        $this->post(route('mail-links.review.store', $this->token()), [
            'requests' => [$this->id(1) => ['choice' => 'correct', 'correction' => 'Het kantoor sluit om 17 uur.']],
        ]);
        Tenancy::for($this->account, function (): void {
            $admin = User::query()->firstOrFail();

            foreach ([0, 2] as $position) {
                app(StatementReview::class)->approve(Statement::query()->findOrFail($this->id($position)), $admin);
            }
        });

        // Waiting for an admin: on the mail, in the approvals and in their count.
        $this->actingAs($admin)
            ->get(route('emails.show', $this->email))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.runs.1.details.statements.1.senderRequest.choice', 'correct')
                ->where('messages.0.runs.1.details.statements.1.senderRequest.correction', 'Het kantoor sluit om 17 uur.'));

        $this->actingAs($admin)
            ->get(route('knowledge.approvals'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contributions', 1)
                ->where('contributions.0.requests', 1));

        $this->actingAs($admin)
            ->get(route('knowledge.contributions.show', Tenancy::for($this->account, fn () => $this->email->readRun()->value('id'))))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.waits', false)
                ->has('contribution.requests', 1)
                ->where('contribution.requests.0.id', $this->id(1))
                ->where('contribution.requests.0.correction', 'Het kantoor sluit om 17 uur.'));

        $this->assertSame(1, Tenancy::for($this->account, fn () => app(ApprovalQueue::class)->count()));

        $this->actingAs($admin)
            ->post(route('emails.statements.handled', [$this->email, $this->id(1)]))
            ->assertRedirect();

        $this->assertFalse($this->interpretation()->needs_review);
        $this->assertSame(0, Tenancy::for($this->account, fn () => app(ApprovalQueue::class)->count()));
    }

    public function test_a_correction_says_what_is_right(): void
    {
        $this->post(route('mail-links.review.store', $this->token()), ['requests' => [$this->id(2) => ['choice' => 'correct', 'correction' => '']]])
            ->assertSessionHasErrors('requests.'.$this->id(2).'.correction');

        $this->post(route('mail-links.review.store', $this->token()), ['requests' => [$this->id(2) => ['choice' => 'correct', 'correction' => 'Garage Zuid.']]])
            ->assertSessionHasNoErrors();

        // Waiting still, so out at once; the correction stays for an admin.
        $interpretation = $this->interpretation();
        $this->assertSame('rejected', ($interpretation->statements ?? [])[2]['review']);
        $this->assertTrue($interpretation->statementModels[2]->hasOpenRequest());
    }

    public function test_an_expired_link_offers_a_new_one_and_changes_nothing(): void
    {
        $token = $this->token();
        $this->travel(49)->hours();

        $this->get(route('mail-links.review.show', $token))
            ->assertInertia(fn (Assert $page) => $page->component('mail-links/expired'));

        $this->post(route('mail-links.review.store', $token), ['requests' => [$this->id(0) => ['choice' => 'withdraw']]]);
        $this->assertSame('pending', ($this->interpretation()->statements ?? [])[0]['review']);
    }

    public function test_a_link_reads_only_its_own_accounts_mail(): void
    {
        $theirs = Tenancy::for(Account::factory()->create(), function (): Email {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create(['email_address' => 'howy@elders.nl'])->id]);
            $this->mailRead($email, RunOutcome::Added, statements: [['statement' => 'Iets.']]);

            return $email;
        });
        $token = app(MailLinks::class)->token(MailLinkPurpose::Review, $theirs->id, 'anna@noordkade.nl', 'nl', $this->account->id);

        $this->get(route('mail-links.review.show', $token))->assertNotFound();
        $this->post(route('mail-links.review.store', $token), ['requests' => [$this->id(0) => ['choice' => 'withdraw']]])->assertNotFound();
    }

    private function token(): string
    {
        return Tenancy::for($this->account, fn () => app(MailLinks::class)->token(MailLinkPurpose::Review, $this->email->id, 'anna@noordkade.nl', 'nl'));
    }

    private function interpretation(): Interpreted
    {
        return Tenancy::for($this->account, fn () => new Interpreted($this->email));
    }

    /**
     * The id of one of the mail's statements, by its place in it.
     */
    private function id(int $position): int
    {
        return $this->interpretation()->statementModels[$position]->id;
    }
}
