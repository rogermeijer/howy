<?php

namespace Tests\Feature\Runs;

use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\FactStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\SenderAccess;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Account;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Mail\Interpretation\StatementReview;
use App\Services\Mail\MailNovelty;
use App\Services\Mail\ThreadContext;
use App\Services\Mail\ThreadReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\Support\Interpreted;
use Tests\TestCase;

/**
 * A mail is read with the conversation before it and what Howy made of that.
 */
class ThreadContextTest extends TestCase
{
    use FakesGmailSending, FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private const string THREE = 'Thuiswerken mag drie dagen per week.';

    private const string FOUR = 'Thuiswerken mag vier dagen per week.';

    private Account $account;

    private Mailbox $mailbox;

    private User $admin;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->rules(senders: [
            'haarlem.nl' => SenderAccess::LearnAndAnswer,
        ])->create(['email_address' => 'kennis@noordkade.nl']));
        $this->fakeKnowledgeAi();
        $this->fakeGmailSend();
    }

    public function test_a_follow_up_is_read_with_the_whole_conversation_and_what_howy_did(): void
    {
        $first = $this->email('Hoeveel vakantiedagen krijg ik?');
        $second = $this->email('En we hebben afgesproken: thuiswerken mag drie dagen.');
        Tenancy::for($this->account, function () use ($first, $second): void {
            $this->mailRead($first, RunOutcome::Answered, answer: ['question' => 'Hoeveel vakantiedagen heb ik per jaar?', 'answer' => 'Je hebt er 25.', 'gaps' => 'Hoeveel parttimers er krijgen.']);
            $this->mailRead($second, RunOutcome::Added, statements: [['statement' => self::THREE]]);
        });

        $this->fakeMailAi(['question' => 'Hoeveel vakantiedagen krijgen deeltijders per jaar?']);
        $third = $this->email('En voor deeltijders?');
        $read = $this->interpret($third);

        EmailClassifier::assertPrompted(function (AgentPrompt $prompt) use ($first): bool {
            $text = $prompt->prompt;
            $id = Tenancy::for($this->account, fn () => Email::query()->whereKeyNot($first->id)->orderBy('id')->firstOrFail()->learnRun->statements[0]->id);

            return str_contains($text, '<thread>')
                && strpos($text, 'Hoeveel vakantiedagen krijg ik?') < strpos($text, 'En we hebben afgesproken')
                && str_contains($text, '<asked>Hoeveel vakantiedagen heb ik per jaar?</asked>')
                && str_contains($text, '<answered>Je hebt er 25.</answered>')
                && str_contains($text, "<statement id=\"E{$id}\" state=\"waiting\">".self::THREE.'</statement>')
                && str_contains($text, '<missing>Hoeveel parttimers er krijgen.</missing>')
                // Names and dates only: no addresses.
                && ! str_contains($text, 'tom@haarlem.nl');
        });

        $this->assertSame([$first->id, $second->id], Tenancy::for($this->account, fn () => $read->run?->reading?->context_email_ids));
        $this->assertSame('Hoeveel vakantiedagen krijgen deeltijders per jaar?', $read->question);
        // The thread is not where an answer comes from: with nothing in the
        // knowledge base there is none.
        QuestionAnswerer::assertNeverPrompted();
        $this->assertSame(RunOutcome::NotFound, $read->outcome);
    }

    public function test_a_correction_takes_the_place_of_what_still_waits(): void
    {
        $earlier = $this->told(self::THREE);
        $this->tells(self::FOUR, corrects: $earlier->statementModels[0]->id);
        $read = $this->interpret($this->email('Toch vier dagen.'));

        Tenancy::for($this->account, function () use ($earlier, $read): void {
            $old = $earlier->statementModels[0]->refresh();
            $this->assertSame(StatementReviewStatus::Replaced, $old->review);
            $this->assertSame($read->statementModels[0]->id, $old->replaced_by_id);

            // One claim to decide on, as it was last made.
            $this->assertSame([self::FOUR], KnowledgeFact::query()->pluck('statement')->all());
            $this->assertSame(StatementVerdict::New, $read->statementModels[0]->verdict);

            $this->assertSame(RunStatus::Done, $old->run->refresh()->status);
            $this->assertSame(RunOutcome::Replaced, $old->run->outcome);
            $this->assertSame(RunStatus::Done, $earlier->email->readRun()->sole()->status);
        });

        $this->assertTrue($read->needs_review);
    }

    public function test_a_correction_of_what_was_approved_is_a_conflict_with_it(): void
    {
        $earlier = $this->told(self::THREE);
        Tenancy::for($this->account, fn () => app(StatementReview::class)->approve($earlier->statementModels[0], $this->admin));
        $fact = Tenancy::for($this->account, fn () => KnowledgeFact::query()->sole());

        $this->tells(self::FOUR, corrects: $earlier->statementModels[0]->id, contradicts: $fact->id);
        $read = $this->interpret($this->email('Toch vier dagen.'));

        $this->assertSame(RunOutcome::Conflict, $read->outcome);
        $this->assertSame($fact->id, $read->statementModels[0]->existing_fact_id);
        $this->assertSame(FactStatus::Supplementary, Tenancy::for($this->account, fn () => $fact->refresh()->status));
    }

    public function test_what_was_turned_down_in_the_thread_is_not_proposed_again(): void
    {
        $earlier = $this->told(self::THREE);
        Tenancy::for($this->account, fn () => app(StatementReview::class)->reject($earlier->statementModels[0], $this->admin));

        $this->tells(self::THREE);
        $read = $this->interpret($this->email('Zoals gezegd: drie dagen thuiswerken.'));

        $this->assertSame(StatementReviewStatus::Rejected, $read->statementModels[0]->review);
        $this->assertFalse($read->needs_review);
        $this->assertSame(0, Tenancy::for($this->account, fn () => KnowledgeFact::query()->count()));
    }

    public function test_mail_howy_left_alone_or_never_read_is_not_read_along(): void
    {
        Tenancy::for($this->account, function (): void {
            $this->email('Van iemand die we negeren.')->forceFill(['skip_reason' => EmailSkipReason::SenderNotAllowed])->save();
            $this->email('Automatisch verstuurd.')->forceFill(['skip_reason' => EmailSkipReason::Automated])->save();
            $this->email('Uit de geschiedenis.', ['source' => EmailSource::Import]);
            $this->mailRead($this->email('Wel gelezen.'));
        });

        $thread = $this->context($this->email('En nu?'));

        $this->assertStringContainsString('Wel gelezen.', (string) $thread->thread);
        foreach (['negeren', 'Automatisch', 'geschiedenis'] as $left) {
            $this->assertStringNotContainsString($left, (string) $thread->thread);
        }
    }

    public function test_a_long_conversation_fits_newest_first_and_older_ones_by_how_they_were_read(): void
    {
        config(['knowledge.mail.thread_max_chars' => 400]);

        Tenancy::for($this->account, function (): void {
            $this->mailRead($this->email('Heel oud bericht. '.str_repeat('lang ', 100)), summary: 'Vroeg naar het oude beleid.');
            $this->mailRead($this->email('Het nieuwste bericht.'));
        });

        $thread = (string) $this->context($this->email('En nu?'))->thread;

        $this->assertStringContainsString('Het nieuwste bericht.', $thread);
        $this->assertStringContainsString('Vroeg naar het oude beleid.', $thread);
        $this->assertStringNotContainsString('Heel oud bericht.', $thread);
        $this->assertLessThan(600, mb_strlen($thread));
    }

    public function test_the_same_thread_of_another_account_never_comes_along(): void
    {
        $theirs = Account::factory()->create();
        Tenancy::for($theirs, function (): void {
            $mailbox = Mailbox::factory()->create(['email_address' => 'howy@elders.nl']);
            $email = Email::factory()->create([
                'mailbox_id' => $mailbox->id,
                'provider_thread_id' => 'thread-1',
                'message_id_header' => '<mail-0@mail.gmail.com>',
                'content_text' => 'Geheim van een ander.',
                'received_at' => now()->subDay(),
            ]);
            $this->mailRead($email, RunOutcome::Added, statements: [['statement' => 'Geheim van een ander.']]);
        });

        $thread = $this->context($this->email('En nu?', ['in_reply_to' => '<mail-0@mail.gmail.com>']));

        $this->assertNull($thread->thread);
        $this->assertNull($thread->earlier);
        $this->assertSame([], $thread->statements);
    }

    public function test_a_mail_waits_for_earlier_mail_of_its_thread_but_not_for_documents_or_people(): void
    {
        Tenancy::for($this->account, function (): void {
            $first = $this->email('Eerste.');
            $second = $this->email('Tweede.');
            $waits = fn (): bool => app(ThreadContext::class)->isWaitingFor($second->refresh());

            // Came in, not read yet.
            $this->assertTrue($waits());
            // The first one never waits for the second.
            $this->assertFalse(app(ThreadContext::class)->isWaitingFor($first));

            $read = $this->mailBeingRead($first);
            $this->assertTrue($waits());

            // Read, and learning from it: that can matter to the next one.
            $read->update(['worked_at' => now(), 'status' => RunStatus::Running]);
            $learn = Run::factory()->reading($first)->childOf($read)->create(['kind' => RunKind::Learn, 'status' => RunStatus::Running]);
            $this->assertTrue($waits());

            // Waiting for a person, or with a document underway: it goes on.
            $learn->update(['worked_at' => now(), 'status' => RunStatus::ActionRequired]);
            $this->assertFalse($waits());

            // And not for ever.
            $learn->update(['worked_at' => null, 'status' => RunStatus::Running]);
            $this->assertTrue($waits());
            $this->travel((int) config('knowledge.mail.thread_wait_minutes') + 1)->minutes();
            $this->assertFalse($waits());
        });
    }

    private function told(string $statement): Interpreted
    {
        $this->tells($statement);

        return $this->interpret($this->email('Voor de kennisbank: '.$statement));
    }

    private function tells(string $statement, ?int $corrects = null, ?int $contradicts = null): void
    {
        $this->fakeMailAi(
            ['intent' => 'information', 'asks' => false, 'tells' => true, 'question' => '', 'statements' => [
                ['statement' => $statement, 'subject' => 'thuiswerken', 'valid_from' => null, 'corrects' => $corrects === null ? '' : "E{$corrects}"],
            ]],
            verdicts: $contradicts === null ? null : fn (): array => ['verdicts' => [['id' => 'N1', 'verdict' => 'contradicts', 'existing_fact_id' => $contradicts, 'explanation' => 'Drie tegen vier.']]],
        );
    }

    /**
     * The next mail of the thread.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function email(string $text, array $attributes = []): Email
    {
        $this->sent++;

        return Tenancy::for($this->account, fn () => Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'provider_message_id' => "mail-{$this->sent}",
            'provider_thread_id' => 'thread-1',
            'message_id_header' => "<mail-{$this->sent}@mail.gmail.com>",
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'source' => EmailSource::Push,
            'content_text' => $text,
            'sent_at' => now()->addMinutes($this->sent - 60),
            'received_at' => now()->addMinutes($this->sent - 60),
            ...$attributes,
        ]));
    }

    private function context(Email $email): ThreadReading
    {
        return Tenancy::for($this->account, fn () => app(ThreadContext::class)->for($email, app(MailNovelty::class)->read($email)));
    }

    private function interpret(Email $email): Interpreted
    {
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($email->id));

        return Tenancy::for($this->account, fn () => new Interpreted($email));
    }
}
