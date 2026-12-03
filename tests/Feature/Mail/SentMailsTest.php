<?php

namespace Tests\Feature\Mail;

use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Enums\RunOutcome;
use App\Enums\SenderAccess;
use App\Facades\Tenancy;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Account;
use App\Models\Answer;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\User;
use App\Services\Gmail\StoreGmailMessage;
use App\Services\Mail\SentMails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\Fixtures\GmailFixtures;
use Tests\TestCase;

/**
 * A reply Howy sent is an email of its thread, once, whichever way it is
 * come across again.
 */
class SentMailsTest extends TestCase
{
    use FakesGmailSending;
    use FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private const string TEXT = "Je vroeg: \"Hoeveel vakantiedagen?\"\n\n25 dagen.\n\nBronnen:\n- Handboek\n\nWas dit waardevol?\n- Ja: https://howy.test/m/rate/geheim?choice=valuable\n\n-- \nHowy-kennisbank\n";

    private Account $account;

    private Mailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->rules(senders: ['haarlem.nl' => SenderAccess::LearnAndAnswer])->create(['email_address' => 'kennis@noordkade.nl']));
    }

    public function test_a_reply_becomes_an_email_of_its_thread_as_it_is_sent(): void
    {
        $this->fakeGmailSend();
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(answer: fn (): array => ['answered' => true, 'answer' => 'Je hebt 25 dagen.', 'sources' => ['F1'], 'confidence' => 0.9]);

        $question = Tenancy::for($this->account, function (): Email {
            KnowledgeFact::factory()->create(['statement' => 'Medewerkers hebben recht op 25 vakantiedagen per jaar.']);
            $email = $this->question();
            InterpretEmail::dispatchSync($email->id);

            return $email;
        });

        Tenancy::for($this->account, function () use ($question): void {
            $mail = OutboundMail::query()->sole();
            $sent = Email::query()->whereKeyNot($question->id)->sole();

            $this->assertSame($mail->id, $sent->sent_mail_id);
            $this->assertSame([EmailSource::Sent, EmailSkipReason::OwnMail], [$sent->source, $sent->skip_reason]);
            $this->assertSame(['reply-1', 'thread-1'], [$sent->provider_message_id, $sent->provider_thread_id]);
            $this->assertSame('kennis@noordkade.nl', $sent->from_email);
            $this->assertSame([['name' => null, 'email' => 'tom@haarlem.nl']], $sent->to);
            $this->assertSame($question->message_id_header, $sent->in_reply_to);
            $this->assertStringContainsString('Je hebt 25 dagen.', (string) $sent->content_text);
            // What is for the recipient alone stays out.
            $this->assertStringNotContainsString('/m/rate/', (string) $sent->content_text);
            // Nothing to read, and no second run.
            $this->assertFalse($sent->awaitsReading());
            $this->assertSame(0, $sent->runs()->count());
        });
    }

    public function test_one_of_howys_own_mails_stays_out_of_the_inbox(): void
    {
        Tenancy::for($this->account, function (): void {
            OutboundMail::factory()->create(['mailbox_id' => $this->mailbox->id, 'kind' => OutboundMailKind::Welcome, 'status' => OutboundMailStatus::Sent, 'provider_message_id' => 'w1', 'sent_at' => now()]);

            $this->artisan('emails:store-sent')->assertSuccessful();

            $this->assertSame(0, Email::query()->count());
        });
    }

    public function test_replies_sent_before_are_kept_once(): void
    {
        $mail = $this->sentReply();

        $this->artisan('emails:store-sent')->assertSuccessful();
        $this->artisan('emails:store-sent')->assertSuccessful();

        Tenancy::for($this->account, function () use ($mail): void {
            $this->assertSame($mail->id, Email::query()->where('source', EmailSource::Sent)->sole()->sent_mail_id);
        });
    }

    public function test_importing_it_from_gmail_makes_no_second_one(): void
    {
        $mail = $this->sentReply();

        Tenancy::for($this->account, function () use ($mail): void {
            $kept = app(SentMails::class)->store($mail);

            $imported = app(StoreGmailMessage::class)->store($this->mailbox, $this->fromGmail(), EmailSource::Import);

            $this->assertSame($kept?->id, $imported->id);
            $this->assertSame(EmailSource::Sent, $imported->source);
            $this->assertSame($mail->id, $imported->sent_mail_id);
            // Still its own words, not the frame Gmail has it in.
            $this->assertStringStartsWith('Je vroeg:', (string) $imported->content_text);
            $this->assertNull($imported->content_html);
        });
    }

    public function test_one_imported_before_it_was_kept_becomes_howys(): void
    {
        $mail = $this->sentReply();
        $imported = Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($this->mailbox, $this->fromGmail(), EmailSource::Import));

        $this->assertSame($mail->id, $imported->sent_mail_id);

        // And one from before that was known at all.
        Tenancy::for($this->account, fn () => $imported->forceFill(['sent_mail_id' => null])->save());
        $this->artisan('emails:store-sent')->assertSuccessful();

        Tenancy::for($this->account, function () use ($imported, $mail): void {
            $this->assertSame($mail->id, $imported->refresh()->sent_mail_id);
            $this->assertSame(2, Email::query()->count());
        });
    }

    public function test_the_thread_and_the_inbox_show_it_as_howys_with_feedback_at_its_own_time(): void
    {
        $mail = $this->sentReply();
        $question = Tenancy::for($this->account, function () use ($mail): Email {
            app(SentMails::class)->store($mail);
            // Rated, and answered again since: it is about the answer they got.
            Answer::query()->sole()->forceFill(['rating' => 'partly', 'rating_note' => 'Niet voor deeltijders.', 'rated_at' => now()])->save();
            Run::query()->where('kind', 'answer')->sole()->update(['superseded_at' => now()]);

            return Email::query()->whereNull('sent_mail_id')->sole();
        });
        $user = User::factory()->withAccount($this->account)->create();

        $this->actingAs($user)
            ->get(route('emails.show', $question))
            ->assertInertia(fn (Assert $page) => $page
                ->has('messages', 2)
                ->where('participants', ['Tom Bakker', 'Howy'])
                ->where('messages.0.id', $question->id)
                ->where('messages.0.isHowy', false)
                ->where('messages.0.feedback.0.from', 'Tom Bakker')
                ->where('messages.0.feedback.0.rating', 'partly')
                ->where('messages.0.feedback.0.note', 'Niet voor deeltijders.')
                ->where('messages.1.isHowy', true)
                ->where('messages.1.contentText', "Je vroeg: \"Hoeveel vakantiedagen?\"\n\n25 dagen.")
                ->where('messages.1.contentTail', fn (string $tail): bool => str_starts_with($tail, 'Bronnen:') && ! str_contains($tail, 'geheim'))
                ->where('messages.1.runs', []));

        $this->actingAs($user)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversations.data.0.count', 2)
                ->where('conversations.data.0.people', ['Tom Bakker', 'Howy'])
                // Still about the mail Howy did something with.
                ->where('conversations.data.0.interpretation.status', 'done'));
    }

    public function test_another_accounts_sent_mail_is_not_taken_for_ours(): void
    {
        $theirs = $this->sentReply();
        $other = Account::factory()->create();

        Tenancy::for($other, function () use ($theirs): void {
            $mailbox = Mailbox::factory()->create(['email_address' => 'kennis@elders.nl']);
            $email = app(StoreGmailMessage::class)->store($mailbox, $this->fromGmail(), EmailSource::Import);

            $this->assertNull($email->sent_mail_id);
            $this->assertNull(app(SentMails::class)->find($mailbox, (string) $theirs->provider_message_id));
        });

        // Nor do their feedback and runs show on a thread of ours.
        $stranger = User::factory()->withAccount($other)->create();
        $this->actingAs($stranger)->get(route('emails.show', (int) $theirs->email_id))->assertNotFound();
    }

    private function question(): Email
    {
        return Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'provider_thread_id' => 'thread-1',
            'message_id_header' => '<vraag@haarlem.nl>',
            'subject' => 'Vakantiedagen',
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'cc' => [],
            'content_text' => 'Hoeveel vakantiedagen heb ik?',
            'received_at' => now()->subHour(),
        ]);
    }

    /**
     * A reply sent, in the log only.
     */
    private function sentReply(): OutboundMail
    {
        return Tenancy::for($this->account, function (): OutboundMail {
            $email = $this->question();
            $this->mailRead($email, RunOutcome::Answered, answer: ['answer' => '25 dagen.']);

            return OutboundMail::factory()->create([
                'mailbox_id' => $this->mailbox->id,
                'email_id' => $email->id,
                'run_id' => Run::query()->where('kind', 'answer')->sole()->id,
                'kind' => OutboundMailKind::Answer,
                'status' => OutboundMailStatus::Sent,
                'recipient' => 'tom@haarlem.nl',
                'subject' => 'Re: Vakantiedagen',
                'text' => self::TEXT,
                'provider_message_id' => 'reply-9',
                'provider_thread_id' => 'thread-1',
                'sent_at' => now()->subMinutes(50),
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function fromGmail(): array
    {
        return GmailFixtures::message('reply-9', ['from' => 'kennis@noordkade.nl', 'threadId' => 'thread-1', 'subject' => 'Re: Vakantiedagen']);
    }
}
