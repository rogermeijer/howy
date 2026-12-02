<?php

namespace Tests\Feature\Mail;

use App\Enums\EmailIntent;
use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\FactStatus;
use App\Enums\InterpretationMode;
use App\Enums\ReplyStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\SenderAccess;
use App\Facades\Tenancy;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\Answer;
use App\Models\Email;
use App\Models\EmailFingerprint;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Gmail\GmailClient;
use App\Services\Gmail\StoreGmailMessage;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\SearchQuery;
use App\Services\Mail\Interpretation\EmailEligibility;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Mailboxes\MailboxRuleEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Prompts\AgentPrompt;
use RuntimeException;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Fixtures\GmailFixtures;
use Tests\Support\Interpreted;
use Tests\TestCase;

class InterpretEmailTest extends TestCase
{
    use FakesGmailSending;
    use FakesKnowledgeAi, RefreshDatabase;

    private const string LEAVE = 'Medewerkers hebben recht op 25 vakantiedagen per jaar.';

    private Account $account;

    private Mailbox $mailbox;

    /** @var array<int, SenderAccess> email id => what Howy may do with its sender, as it arrived */
    private array $access = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        // Colleagues at noordkade.nl, and the outside domains the tests write from.
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->rules(senders: [
            'haarlem.nl' => SenderAccess::LearnAndAnswer,
            'extern.nl' => SenderAccess::LearnAndAnswer,
        ])->create(['email_address' => 'kennis@noordkade.nl']));

        $this->fakeGmailSend();
    }

    public function test_new_mail_addressed_to_the_mailbox_is_queued_for_interpretation(): void
    {
        Queue::fake();
        $mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->rules(senders: ['haarlem.nl' => SenderAccess::LearnAndAnswer])->create(['email_address' => 'support@noordkade.nl']));

        $email = Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($mailbox, GmailFixtures::message('m1'), EmailSource::Push));

        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $email->id
            && $job->tenantAccountId === $this->account->id);
        // Waiting to be read: there is nothing to show of it yet.
        $this->assertTrue(Tenancy::for($this->account, fn () => $email->fresh()?->awaitsReading()));

        // Stored again (a poll overlapping a push): not queued a second time.
        Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($mailbox, GmailFixtures::message('m1'), EmailSource::Poll));
        Queue::assertPushed(InterpretEmail::class, 1);
    }

    public function test_imported_and_own_mail_is_not_interpreted(): void
    {
        Queue::fake();
        $store = app(StoreGmailMessage::class);

        Tenancy::for($this->account, function () use ($store): void {
            $support = Mailbox::factory()->create(['email_address' => 'support@noordkade.nl']);
            $store->store($support, GmailFixtures::message('imported'), EmailSource::Import);
            $store->store($support, GmailFixtures::message('own', ['from' => 'Support <support@noordkade.nl>']), EmailSource::Push);
        });

        Queue::assertNotPushed(InterpretEmail::class);
        Tenancy::for($this->account, function (): void {
            $this->assertSame(0, Run::query()->count());
            $this->assertSame([null, EmailSkipReason::OwnMail], Email::query()->orderBy('id')->get()->map(fn (Email $email): ?EmailSkipReason => $email->skip_reason)->all());
        });
    }

    public function test_mail_the_mailbox_is_only_copied_on_is_interpreted_in_a_listening_role(): void
    {
        Queue::fake();

        // Addressed to support@, so the mailbox under test is only copied.
        $email = Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($this->mailbox, GmailFixtures::message('cc'), EmailSource::Push));

        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $email->id && $job->mode === InterpretationMode::Copied);
    }

    public function test_automated_mail_is_not_interpreted(): void
    {
        Queue::fake();

        $support = Tenancy::for($this->account, fn () => Mailbox::factory()->create(['email_address' => 'support@noordkade.nl']));

        foreach ([['Auto-Submitted', 'auto-replied'], ['Precedence', 'bulk'], ['List-Id', '<news.example.com>']] as $index => [$name, $value]) {
            $message = GmailFixtures::message("auto{$index}");
            $message['payload']['headers'][] = ['name' => $name, 'value' => $value];

            Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($support, $message, EmailSource::Push));
        }

        Queue::assertNotPushed(InterpretEmail::class);
    }

    public function test_mail_from_a_sender_outside_the_rules_is_stored_but_ignored(): void
    {
        Queue::fake();
        $store = app(StoreGmailMessage::class);

        [$outside, $ignored, $inside] = Tenancy::for($this->account, function () use ($store): array {
            $support = Mailbox::factory()->rules(senders: ['piet@noordkade.nl' => SenderAccess::Ignore])->create(['email_address' => 'support@noordkade.nl']);

            return [
                $store->store($support, GmailFixtures::message('outside'), EmailSource::Push),
                $store->store($support, GmailFixtures::message('ignored', ['from' => 'Piet <piet@noordkade.nl>']), EmailSource::Push),
                $store->store($support, GmailFixtures::message('inside', ['from' => 'Anna <anna@noordkade.nl>']), EmailSource::Push),
            ];
        });

        Queue::assertPushed(InterpretEmail::class, 1);
        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $inside->id);

        foreach ([$outside, $ignored] as $email) {
            $interpretation = Tenancy::for($this->account, fn () => new Interpreted($email));

            // Left alone before anything else: the reason, and no run.
            $this->assertSame(EmailSkipReason::SenderNotAllowed, $interpretation->skip_reason);
            $this->assertNull($interpretation->run);
            $this->assertSame(__('The sender is outside the rules of this mailbox.'), $this->leftAlone($email));
        }
    }

    public function test_what_howy_may_do_with_the_sender_is_kept_with_the_mail(): void
    {
        Queue::fake();
        $store = app(StoreGmailMessage::class);

        [$anna, $piet] = Tenancy::for($this->account, function () use ($store): array {
            $support = Mailbox::factory()->rules(senders: ['anna@noordkade.nl' => SenderAccess::Learn])->create(['email_address' => 'support@noordkade.nl']);

            return [
                $store->store($support, GmailFixtures::message('anna', ['from' => 'Anna <anna@noordkade.nl>']), EmailSource::Push),
                $store->store($support, GmailFixtures::message('piet', ['from' => 'Piet <piet@noordkade.nl>']), EmailSource::Push),
            ];
        });

        Queue::assertPushed(InterpretEmail::class, 2);
        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $anna->id && $job->access === SenderAccess::Learn);
        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $piet->id && $job->access === SenderAccess::LearnAndAnswer);
    }

    public function test_a_sender_howy_may_only_answer_is_left_alone_when_the_mailbox_is_only_copied(): void
    {
        Queue::fake();

        // Addressed to support@, so the mailbox under test is only copied.
        $this->listSenders(['tom@haarlem.nl' => SenderAccess::Answer]);
        $email = Tenancy::for($this->account, fn () => app(StoreGmailMessage::class)->store($this->mailbox, GmailFixtures::message('cc'), EmailSource::Push));

        Queue::assertNotPushed(InterpretEmail::class);

        $interpretation = Tenancy::for($this->account, fn () => new Interpreted($email));
        $this->assertSame(EmailSkipReason::CopiedNotLearning, $interpretation->skip_reason);
        $this->assertNull($interpretation->run);
        $this->assertSame(__('Howy only answers this sender, and was only copied on this mail.'), $this->leftAlone($email));
    }

    public function test_a_mailbox_on_a_public_domain_reads_only_the_senders_listed(): void
    {
        Queue::fake();
        $store = app(StoreGmailMessage::class);

        [$stranger, $listed] = Tenancy::for($this->account, function () use ($store): array {
            // Its own domain would be everyone on gmail.com, so it counts for nothing.
            $mailbox = Mailbox::factory()->rules(SenderAccess::LearnAndAnswer, ['roger@gmail.com' => SenderAccess::LearnAndAnswer])->create(['email_address' => 'howy@gmail.com']);

            return [
                $store->store($mailbox, GmailFixtures::message('stranger', ['from' => 'Tom <tom@gmail.com>']), EmailSource::Push),
                $store->store($mailbox, GmailFixtures::message('listed', ['from' => 'Roger <roger@gmail.com>']), EmailSource::Push),
            ];
        });

        Queue::assertPushed(InterpretEmail::class, 1);
        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job) => $job->emailId === $listed->id);
        $this->assertSame(EmailSkipReason::SenderNotAllowed, Tenancy::for($this->account, fn () => (new Interpreted($stranger))->skip_reason));
    }

    public function test_a_question_is_answered_from_the_knowledge_base_in_its_thread(): void
    {
        $this->fakeKnowledgeAi();
        $fact = $this->fact(self::LEAVE);
        $this->fakeMailAi(answer: function (string $prompt): array {
            $this->assertStringContainsString(self::LEAVE, $prompt);
            $this->assertStringNotContainsString('tom@haarlem.nl', $prompt);

            return ['answered' => true, 'answer' => 'Je hebt recht op 25 vakantiedagen per jaar.', 'sources' => ['F1'], 'confidence' => 0.9];
        });

        $email = $this->email(['content_text' => "Hoeveel vakantiedagen heb ik?\n\nTom (tom@haarlem.nl)"]);
        $interpretation = $this->interpret($email);

        $this->assertTrue($interpretation->wasRead());
        $this->assertSame(RunStatus::Done, $interpretation->run?->status);
        $this->assertSame(EmailIntent::Question, $interpretation->intent);
        $this->assertSame(RunOutcome::Answered, $interpretation->outcome);
        $this->assertSame('Hoeveel vakantiedagen heb ik per jaar?', $interpretation->question);
        $this->assertSame('document', $interpretation->citations[0]['type'] ?? null);
        $this->assertSame($fact->document_id, $interpretation->citations[0]['id'] ?? null);
        $this->assertSame(ReplyStatus::Sent, $interpretation->reply_status);
        $this->assertSame('reply-1', $interpretation->reply_provider_message_id);
        // Under the answer, the links to rate it.
        $this->assertStringContainsString('/m/rate/', (string) $interpretation->reply_text);
        $this->assertStringContainsString('choice=outdated', (string) $interpretation->reply_text);

        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, '[email]')
            && ! str_contains($prompt->prompt, 'tom@haarlem.nl'));

        Http::assertSent(function (Request $request): bool {
            $raw = $this->decodedRaw($request);

            return $request->url() === GmailClient::BASE_URL.'/messages/send'
                && $request['threadId'] === 'thread-1'
                && str_contains($raw, 'In-Reply-To: <original@mail.gmail.com>')
                && str_contains($raw, 'To: tom@haarlem.nl')
                && str_contains($raw, 'Subject: Re: Vakantiedagen')
                // Quoted-printable may wrap anywhere, so read the text decoded.
                && str_contains(quoted_printable_decode($raw), 'Je hebt recht op 25 vakantiedagen per jaar.')
                && str_contains($raw, 'Bronnen:')
                // The designed HTML goes along with the plain text.
                && str_contains($raw, 'Content-Type: text/html')
                && str_contains($raw, 'Antwoord uit de kennisbank')
                && str_contains($raw, 'Je vroeg')
                // The wordmark is type, so the reply carries no image or attachment.
                && ! str_contains($raw, 'multipart/related')
                && ! str_contains($raw, 'Content-Disposition')
                && ! str_contains($raw, 'cid:');
        });

        $this->assertTrue(Tenancy::for($this->account, fn () => AiUsageRecord::query()->where('step', 'mail_classify')->where('subject_type', 'email')->exists()));
        $this->assertTrue(Tenancy::for($this->account, fn () => AiUsageRecord::query()->where('step', 'mail_answer')->exists()));
    }

    public function test_why_it_read_and_answered_so_is_kept(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi(
            ['reasoning' => 'De afzender vraagt naar het recht op vakantiedagen.'],
            fn (): array => ['reasoning' => 'Geen bron noemt deeltijders.', 'answered' => false, 'answer' => '', 'sources' => []],
        );

        $interpretation = $this->interpret($this->email(['content_text' => 'Hoeveel vakantiedagen heb ik?']));

        Tenancy::for($this->account, function () use ($interpretation): void {
            $this->assertSame('De afzender vraagt naar het recht op vakantiedagen.', $interpretation->run?->reading?->reasoning);

            // Without an answer too: what was looked at and why it was not enough.
            $answer = Answer::query()->sole();
            $this->assertNull($answer->answer);
            $this->assertSame('Geen bron noemt deeltijders.', $answer->reasoning);
            $this->assertCount(1, $answer->considered ?? []);
        });
    }

    public function test_an_answer_tells_the_sender_what_the_knowledge_base_does_not_know_yet(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi(answer: fn (): array => [
            'answered' => true,
            'answer' => 'Je hebt recht op 25 vakantiedagen per jaar.',
            'missing' => 'Of je ze mag meenemen naar volgend jaar, staat niet in de kennisbank.',
            'sources' => ['F1'],
            'confidence' => 0.8,
        ]);

        $interpretation = $this->interpret($this->email());

        $this->assertSame(RunOutcome::Answered, $interpretation->outcome);
        $this->assertStringContainsString('Nog niet in de kennisbank: Of je ze mag meenemen', (string) $interpretation->reply_text);
    }

    public function test_a_reply_copies_in_everyone_else_the_mail_was_addressed_to(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();

        $interpretation = $this->interpret($this->email([
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl'], ['name' => 'Anna', 'email' => 'Anna@noordkade.nl']],
            'cc' => [['name' => null, 'email' => 'piet@extern.nl'], ['name' => null, 'email' => 'tom@haarlem.nl']],
        ]));

        $this->assertSame(['tom@haarlem.nl', 'anna@noordkade.nl', 'piet@extern.nl'], $interpretation->reply_recipients);

        Http::assertSent(function (Request $request): bool {
            $raw = $this->decodedRaw($request);

            return str_contains($raw, 'To: tom@haarlem.nl')
                && str_contains($raw, 'Cc: anna@noordkade.nl, piet@extern.nl')
                && ! str_contains($raw, 'kennis@noordkade.nl, ');
        });
    }

    public function test_only_the_people_howy_may_answer_are_copied_in(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        $this->listSenders([
            'haarlem.nl' => SenderAccess::LearnAndAnswer,
            'extern.nl' => SenderAccess::Ignore,
            'lisa@klant.nl' => SenderAccess::Learn,
        ]);

        $interpretation = $this->interpret($this->email([
            'cc' => [['name' => null, 'email' => 'anna@noordkade.nl'], ['name' => null, 'email' => 'piet@extern.nl'], ['name' => null, 'email' => 'lisa@klant.nl']],
        ]));

        // Howy learns from Lisa, but never writes to her.
        $this->assertSame(['tom@haarlem.nl', 'anna@noordkade.nl'], $interpretation->reply_recipients);
        Http::assertSent(fn (Request $request): bool => $request->url() === GmailClient::BASE_URL.'/messages/send'
            && ! str_contains($this->decodedRaw($request), 'piet@extern.nl')
            && ! str_contains($this->decodedRaw($request), 'lisa@klant.nl'));

        // The sender ignored: nothing goes out, not even to those copied in.
        $this->listSenders(['haarlem.nl' => SenderAccess::Ignore]);
        $blocked = $this->interpret($this->email(['cc' => [['name' => null, 'email' => 'anna@noordkade.nl']]]));

        $this->assertSame(ReplyStatus::Blocked, $blocked->reply_status);
        $this->assertSame(1, $this->gmailSendCount());
    }

    public function test_a_request_to_the_mailbox_alone_is_answered_like_a_question(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi(['question' => 'Schrijf een alinea over hoeveel vakantiedagen medewerkers per jaar hebben.'], answer: fn (): array => [
            'answered' => true, 'answer' => 'Medewerkers hebben recht op 25 vakantiedagen per jaar.', 'sources' => ['F1'], 'confidence' => 0.9,
        ]);

        $interpretation = $this->interpret($this->email(['content_text' => 'Kan je een alinea schrijven over onze vakantiedagen?']));

        // The classifier is told the mail was written to the mailbox alone.
        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Written to: the knowledge mailbox alone'));
        $this->assertSame(RunOutcome::Answered, $interpretation->outcome);
        $this->assertSame(ReplyStatus::Sent, $interpretation->reply_status);
    }

    public function test_a_mail_to_the_mailbox_and_others_is_not_said_to_be_for_it_alone(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'other', 'question' => '']);

        $this->interpret($this->email([
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl'], ['name' => 'Anna', 'email' => 'anna@noordkade.nl']],
            'content_text' => 'Kan je een alinea schrijven over onze verlofregeling?',
        ]));

        EmailClassifier::assertNotPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Written to:'));
        Http::assertNothingSent();
    }

    public function test_an_answer_that_is_not_sure_enough_is_kept_but_not_sent(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi(answer: fn (): array => ['answered' => true, 'answer' => 'Waarschijnlijk 25 dagen.', 'sources' => ['F1'], 'confidence' => 0.5]);

        $interpretation = $this->interpret($this->email());

        $this->assertSame(RunOutcome::Unsure, $interpretation->outcome);
        $this->assertSame('Waarschijnlijk 25 dagen.', $interpretation->answer);
        $this->assertSame(ReplyStatus::None, $interpretation->reply_status);
        Http::assertNothingSent();
    }

    public function test_a_question_without_an_answer_gets_a_not_found_reply(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();

        $interpretation = $this->interpret($this->email());

        $this->assertSame(RunOutcome::NotFound, $interpretation->outcome);
        $this->assertSame(ReplyStatus::Sent, $interpretation->reply_status);
        $this->assertStringContainsString('Hier weet de kennisbank nog niets over.', (string) $interpretation->reply_text);

        // Nothing to answer from: the answering model is not even asked.
        QuestionAnswerer::assertNeverPrompted();
    }

    public function test_new_information_waits_for_review_and_once_approved_is_found_citing_the_mail(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'information', 'question' => '', 'statements' => [
            ['statement' => 'De thuiswerkvergoeding is vanaf 1 januari 2027 3 euro per dag.', 'subject' => 'Thuiswerken', 'valid_from' => '2027-01-01', 'flag' => ''],
        ]]);

        $email = $this->email(['subject' => 'Thuiswerkvergoeding']);
        $interpretation = $this->interpret($email);

        $this->assertSame(RunOutcome::Added, $interpretation->outcome);
        $this->assertSame(ReplyStatus::None, $interpretation->reply_status);
        $this->assertTrue($interpretation->needs_review);
        $this->assertSame('new', $interpretation->statements[0]['verdict'] ?? null);
        $this->assertSame('pending', $interpretation->statements[0]['review'] ?? null);
        $this->assertNull($interpretation->statements[0]['flag'] ?? null);

        $fact = Tenancy::for($this->account, fn () => KnowledgeFact::query()->sole());
        $this->assertSame($interpretation->statements[0]['fact_id'] ?? null, $fact->id);
        $this->assertSame('email', $fact->source_type);
        $this->assertSame($email->id, $fact->source_id);
        $this->assertSame(FactStatus::Proposed, $fact->status);
        $this->assertSame('thuiswerken', $fact->subject);
        $this->assertSame('2027-01-01', $fact->valid_from?->toDateString());
        $this->assertNotNull($fact->embedding);

        // Proposed: kept, but not found until someone approves it.
        $search = fn () => Tenancy::for($this->account, fn () => app(KnowledgeSearch::class)->search(new SearchQuery('thuiswerkvergoeding per dag')));
        $this->assertSame([], $search()->facts);

        $admin = User::factory()->withAccount($this->account)->create();
        $this->actingAs($admin)
            ->post(route('emails.statements.approve', [$email, $interpretation->statementModels[0]]))
            ->assertRedirect();

        $this->assertSame($email->id, $search()->facts[0]->emailId ?? null);
        $this->assertSame('Thuiswerkvergoeding', $search()->facts[0]->emailSubject ?? null);
        Http::assertNothingSent();
    }

    public function test_interpreting_again_replaces_what_was_proposed_before(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'information', 'statements' => [['statement' => 'Eerste lezing.', 'subject' => null, 'valid_from' => null]]]);
        $email = $this->email();
        $this->interpret($email);

        $this->fakeMailAi(['intent' => 'information', 'statements' => [['statement' => 'Tweede lezing.', 'subject' => null, 'valid_from' => null]]]);
        $this->interpret($email, force: true);

        $this->assertSame(['Tweede lezing.'], Tenancy::for($this->account, fn () => KnowledgeFact::query()->pluck('statement')->all()));
    }

    public function test_information_the_knowledge_base_already_holds_is_not_added_again(): void
    {
        $this->fakeKnowledgeAi();
        $existing = $this->fact(self::LEAVE);
        $this->fakeMailAi(['intent' => 'information', 'statements' => [
            ['statement' => '  medewerkers hebben recht op 25 vakantiedagen  per jaar.', 'subject' => 'verlof', 'valid_from' => null],
        ]]);

        $interpretation = $this->interpret($this->email());

        $this->assertSame(RunOutcome::Duplicate, $interpretation->outcome);
        $this->assertSame($existing->id, $interpretation->statements[0]['existing_fact_id'] ?? null);
        $this->assertSame(1, Tenancy::for($this->account, fn () => KnowledgeFact::query()->count()));
        FactConflictChecker::assertNeverPrompted();
    }

    public function test_contradicting_information_is_held_and_explained_to_the_sender(): void
    {
        $this->fakeKnowledgeAi();
        $existing = $this->fact(self::LEAVE);
        $this->fakeMailAi(
            ['intent' => 'information', 'statements' => [
                ['statement' => 'Medewerkers hebben recht op 30 vakantiedagen per jaar.', 'subject' => 'verlof', 'valid_from' => null],
                ['statement' => 'Het kantoor is op 5 december gesloten.', 'subject' => 'feestdagen', 'valid_from' => null],
            ]],
            verdicts: function (string $prompt) use ($existing): array {
                $this->assertStringContainsString("<fact id=\"{$existing->id}\"", $prompt);

                return ['verdicts' => [
                    ['id' => 'N1', 'verdict' => 'contradicts', 'existing_fact_id' => $existing->id, 'explanation' => 'De kennisbank noemt 25 dagen, de mail 30.'],
                ]];
            },
        );

        $interpretation = $this->interpret($this->email());

        $this->assertSame(RunOutcome::Conflict, $interpretation->outcome);
        $this->assertSame('conflict', $interpretation->statements[0]['verdict'] ?? null);
        $this->assertSame(self::LEAVE, $interpretation->statements[0]['existing_statement'] ?? null);
        $this->assertSame('new', $interpretation->statements[1]['verdict'] ?? null);

        // The conflicting statement stays out; the other one goes in.
        $statements = Tenancy::for($this->account, fn () => KnowledgeFact::query()->pluck('statement')->all());
        $this->assertNotContains('Medewerkers hebben recht op 30 vakantiedagen per jaar.', $statements);
        $this->assertContains('Het kantoor is op 5 december gesloten.', $statements);

        $this->assertSame(ReplyStatus::Sent, $interpretation->reply_status);
        $reply = (string) $interpretation->reply_text;
        $this->assertStringContainsString('Je schreef: "Medewerkers hebben recht op 30 vakantiedagen per jaar."', $reply);
        $this->assertStringContainsString('De kennisbank zegt: "'.self::LEAVE.'"', $reply);
        $this->assertStringContainsString('De kennisbank noemt 25 dagen, de mail 30.', $reply);
        $this->assertStringContainsString('Het andere punt uit je mail staat nu in de kennisbank.', $reply);
        $this->assertStringContainsString('Toegevoegd: Het kantoor is op 5 december gesloten.', $reply);
    }

    public function test_a_reply_the_rules_do_not_allow_is_kept_but_not_sent(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();

        // Read as it would have been, but the rules changed before the reply.
        foreach ([
            'ignored domain' => ['haarlem.nl' => SenderAccess::Ignore],
            'ignored address' => ['haarlem.nl' => SenderAccess::LearnAndAnswer, 'tom@haarlem.nl' => SenderAccess::Ignore],
            'learned from only' => ['haarlem.nl' => SenderAccess::Learn],
            'not listed' => ['jan@haarlem.nl' => SenderAccess::LearnAndAnswer],
        ] as $case => $senders) {
            $this->listSenders($senders);

            $interpretation = $this->interpret($this->email());

            $this->assertSame(ReplyStatus::Blocked, $interpretation->reply_status, $case);
            $this->assertNotNull($interpretation->reply_text, $case);
        }

        Http::assertNothingSent();
    }

    public function test_a_question_from_a_sender_howy_may_only_learn_from_is_not_answered(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi();
        $this->listSenders(['tom@haarlem.nl' => SenderAccess::Learn]);

        $interpretation = $this->interpret($this->arrived($this->email()));

        $this->assertSame(EmailIntent::Question, $interpretation->intent);
        $this->assertSame(RunOutcome::NoAction, $interpretation->outcome);
        $this->assertSame(ReplyStatus::None, $interpretation->reply_status);
        $this->assertSame('sender_not_answered', $interpretation->run?->reading?->decisions[0]['reason'] ?? null);
        QuestionAnswerer::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_a_question_from_a_sender_howy_may_only_answer_is_answered(): void
    {
        $this->fakeKnowledgeAi();
        $this->fact(self::LEAVE);
        $this->fakeMailAi(answer: fn (): array => ['answered' => true, 'answer' => 'Je hebt recht op 25 vakantiedagen per jaar.', 'sources' => ['F1'], 'confidence' => 0.9]);
        $this->listSenders(['haarlem.nl' => SenderAccess::Answer]);

        $interpretation = $this->interpret($this->arrived($this->email()));

        $this->assertSame(SenderAccess::Answer, $interpretation->sender_access);
        $this->assertSame(RunOutcome::Answered, $interpretation->outcome);
        $this->assertSame(ReplyStatus::Sent, $interpretation->reply_status);
        $this->assertSame('asked_to_howy', $interpretation->run?->reading?->decisions[0]['reason'] ?? null);
    }

    public function test_information_from_a_sender_howy_may_only_answer_is_not_learned(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'information', 'question' => '', 'statements' => [
            ['statement' => 'De thuiswerkvergoeding is vanaf 1 januari 2027 3 euro per dag.', 'subject' => 'Thuiswerken', 'valid_from' => '2027-01-01', 'flag' => ''],
        ]]);
        $this->listSenders(['tom@haarlem.nl' => SenderAccess::Answer]);

        $interpretation = $this->interpret($this->arrived($this->email(['content_text' => 'De thuiswerkvergoeding wordt 3 euro per dag.'])));

        $this->assertSame(EmailIntent::Information, $interpretation->intent);
        $this->assertSame(RunOutcome::NoAction, $interpretation->outcome);
        $this->assertSame([], $interpretation->statements);
        $this->assertSame('sender_not_learned_from', $interpretation->run?->reading?->decisions[1]['reason'] ?? null);
        $this->assertSame(0, Tenancy::for($this->account, fn () => KnowledgeFact::query()->count()));
        // Not marked as read: forwarded later by someone Howy learns from, it is still new.
        $this->assertSame(0, Tenancy::for($this->account, fn () => EmailFingerprint::query()->count()));
        Http::assertNothingSent();
    }

    public function test_a_conflict_from_a_sender_howy_may_only_learn_from_is_flagged_without_a_reply(): void
    {
        $this->fakeKnowledgeAi();
        $existing = $this->fact(self::LEAVE);
        $this->fakeMailAi(
            ['intent' => 'information', 'statements' => [
                ['statement' => 'Medewerkers hebben recht op 30 vakantiedagen per jaar.', 'subject' => 'verlof', 'valid_from' => null],
            ]],
            verdicts: fn (): array => ['verdicts' => [
                ['id' => 'N1', 'verdict' => 'contradicts', 'existing_fact_id' => $existing->id, 'explanation' => 'De kennisbank noemt 25 dagen, de mail 30.'],
            ]],
        );
        $this->listSenders(['tom@haarlem.nl' => SenderAccess::Learn]);

        $interpretation = $this->interpret($this->arrived($this->email()));

        $this->assertSame(RunOutcome::Conflict, $interpretation->outcome);
        $this->assertSame(ReplyStatus::None, $interpretation->reply_status);
        $this->assertNull($interpretation->reply_text);
        Http::assertNothingSent();
    }

    public function test_reading_a_mail_howy_ignored_on_arrival_on_request_reads_it_in_full(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'information', 'question' => '', 'statements' => [
            ['statement' => 'Het kantoor is op 5 december gesloten.', 'subject' => 'feestdagen', 'valid_from' => null],
        ]]);
        $this->listSenders(['tom@haarlem.nl' => SenderAccess::Ignore]);
        $email = $this->arrived($this->email());

        $interpretation = $this->interpret($email, force: true);

        $this->assertSame(SenderAccess::LearnAndAnswer, $interpretation->sender_access);
        $this->assertSame(RunOutcome::Added, $interpretation->outcome);
    }

    public function test_a_reply_goes_out_once_even_when_the_mail_is_interpreted_again(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        $email = $this->email();

        $this->interpret($email);
        $this->interpret($email, force: true);
        // A redelivered job leaves a finished interpretation alone.
        $this->interpret($email);

        $this->assertSame(1, $this->gmailSendCount());
        EmailClassifier::assertPromptedTimes(2);
    }

    public function test_without_an_ai_provider_the_mail_is_skipped(): void
    {
        config(['ai.providers.openai.key' => null]);

        $interpretation = $this->interpret($this->email());

        $this->assertSame(EmailSkipReason::NoAiProvider, $interpretation->skip_reason);
        $this->assertNull($interpretation->run);
        Http::assertNothingSent();
    }

    public function test_a_failing_interpretation_is_marked_failed(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        EmailClassifier::fake(fn () => throw new RuntimeException('Provider down'));

        $email = $this->email();

        try {
            $this->interpret($email);
            $this->fail('The job should have thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Provider down', $exception->getMessage());
        }

        $interpretation = Tenancy::for($this->account, fn () => new Interpreted($email));
        $this->assertSame(RunStatus::Failed, $interpretation->run?->status);
        $this->assertSame('Provider down', $interpretation->error);
    }

    public function test_mail_that_is_not_about_anything_needs_no_action(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'other', 'summary' => 'Een bedankje.', 'question' => '']);

        $interpretation = $this->interpret($this->email());

        $this->assertSame(EmailIntent::Other, $interpretation->intent);
        $this->assertSame(RunOutcome::NoAction, $interpretation->outcome);
        $this->assertSame(ReplyStatus::None, $interpretation->reply_status);
        Http::assertNothingSent();
    }

    public function test_the_command_interprets_a_mail_on_demand(): void
    {
        $this->fakeKnowledgeAi();
        $this->fakeMailAi(['intent' => 'other', 'question' => '']);
        $email = $this->email();

        $this->artisan('mail:interpret', ['account' => $this->account->id, 'email' => $email->id])
            ->expectsOutputToContain('no_action')
            ->assertSuccessful();

        $other = Account::factory()->create();
        $this->artisan('mail:interpret', ['account' => $other->id, 'email' => $email->id])->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function email(array $attributes = []): Email
    {
        return Tenancy::for($this->account, fn () => Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'provider_thread_id' => 'thread-1',
            'message_id_header' => '<original@mail.gmail.com>',
            'subject' => 'Vakantiedagen',
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'content_text' => 'Hoeveel vakantiedagen heb ik?',
            ...$attributes,
        ]));
    }

    /**
     * What the mail's arrival leaves: what the mailbox's rules let Howy do with
     * the sender then, or why it is left alone.
     */
    private function arrived(Email $email): Email
    {
        Tenancy::for($this->account, function () use ($email): void {
            $eligibility = app(EmailEligibility::class);

            $this->access[$email->id] = $eligibility->access($email, $this->mailbox);
            $email->forceFill(['skip_reason' => $eligibility->skipReason($email, $this->mailbox)])->save();
        });

        return $email;
    }

    /**
     * List exactly these senders on the mailbox under test.
     *
     * @param  array<string, SenderAccess>  $senders
     */
    private function listSenders(array $senders): void
    {
        Tenancy::for($this->account, function () use ($senders): void {
            $this->mailbox->rules()->delete();

            app(MailboxRuleEditor::class)->apply($this->mailbox, SenderAccess::LearnAndAnswer, array_map(
                fn (string $entry, SenderAccess $access): array => ['entry' => $entry, 'access' => $access],
                array_keys($senders),
                array_values($senders),
            ));
        });
    }

    private function interpret(Email $email, bool $force = false): Interpreted
    {
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($email->id, $force, access: $this->access[$email->id] ?? null));

        return Tenancy::for($this->account, fn () => new Interpreted($email));
    }

    private function leftAlone(Email $email): ?string
    {
        return Tenancy::for($this->account, fn () => app(InterpretationPresenter::class)->leftAlone(Email::query()->findOrFail($email->id))['label'] ?? null);
    }

    private function fact(string $statement): KnowledgeFact
    {
        return Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create([
            'statement' => $statement,
            'subject' => 'verlof',
            'content_hash' => hash('sha256', mb_strtolower($statement)),
            'embedding' => $this->fakeVector('verlof: '.$statement, (int) config('knowledge.embeddings.dimensions')),
            'embedding_model' => config('knowledge.embeddings.model'),
        ]));
    }

    private function decodedRaw(Request $request): string
    {
        // Only a send carries a message; a lookup of its Message-ID does not.
        return isset($request['raw']) ? (string) base64_decode(strtr((string) $request['raw'], '-_', '+/')) : '';
    }
}
