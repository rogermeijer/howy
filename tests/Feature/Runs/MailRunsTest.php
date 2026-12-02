<?php

namespace Tests\Feature\Runs;

use App\Enums\EmailSkipReason;
use App\Enums\FactStatus;
use App\Enums\InterpretationMode;
use App\Enums\OutboundMailStatus;
use App\Enums\ReplyStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\SenderAccess;
use App\Enums\StatementReviewStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\ProcessDocumentVersion;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\InterpretEmail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailFingerprint;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Gmail\GmailClient;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Mail\Interpretation\StatementReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Support\Interpreted;
use Tests\TestCase;

/**
 * What reading a mail sets off, as runs of their own.
 */
class MailRunsTest extends TestCase
{
    use FakesGmailSending, FakesKnowledgeAi, RefreshDatabase;

    private const string CLOSED = 'Het kantoor is op 5 december gesloten.';

    private Account $account;

    private Mailbox $mailbox;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->rules(senders: [
            'haarlem.nl' => SenderAccess::LearnAndAnswer,
        ])->create(['email_address' => 'kennis@noordkade.nl']));
        $this->fakeKnowledgeAi();
        $this->fakeGmailSend();
    }

    public function test_one_mail_can_ask_tell_and_bring_several_files(): void
    {
        Queue::fake([ProcessDocumentVersion::class]);
        Http::fake([GmailClient::BASE_URL.'/messages/*/attachments/*' => Http::sequence()
            ->push(['data' => rtrim(strtr(base64_encode('# Verlof'), '+/', '-_'), '=')])
            ->push(['data' => rtrim(strtr(base64_encode('# Handboek'), '+/', '-_'), '=')])]);
        $this->reads([
            'asks' => true,
            'tells' => true,
            'statements' => [['statement' => self::CLOSED, 'subject' => 'kantoor', 'valid_from' => null]],
            'attachments' => [['id' => 'A1', 'use' => 'knowledge', 'reason' => ''], ['id' => 'A2', 'use' => 'knowledge', 'reason' => '']],
        ]);

        $email = $this->email(['attachments' => [
            ['filename' => 'verlof.md', 'mime_type' => 'text/markdown', 'size' => 900, 'attachment_id' => 'a1', 'part_id' => '2'],
            ['filename' => 'handboek.md', 'mime_type' => 'text/markdown', 'size' => 900, 'attachment_id' => 'a2', 'part_id' => '3'],
        ]]);
        $read = $this->interpret($email);

        Tenancy::for($this->account, function () use ($email, $read): void {
            $children = Run::query()->where('parent_id', $read->run?->id)->orderBy('id')->get();
            $this->assertSame([RunKind::Answer, RunKind::Learn], $children->whereNotNull('email_id')->pluck('kind')->all());

            // One run per file.
            $documents = $children->whereNotNull('document_version_id');
            $this->assertCount(2, $documents);
            $this->assertSame(DocumentVersion::query()->orderBy('id')->pluck('id')->all(), $documents->pluck('document_version_id')->all());
            $this->assertSame(2, $email->attachmentDecisions()->whereNotNull('document_version_id')->count());

            // Busy while the files are, whatever the rest came to.
            $this->assertSame(RunStatus::Running, $read->run?->status);
            $this->assertNotNull($read->question);
            $this->assertTrue($read->needs_review);
        });

        // Why, per thing it could have done.
        $reading = Tenancy::for($this->account, fn () => $read->run?->reading);
        $this->assertSame([['answer', true], ['learn', true]], array_map(fn (array $decision): array => [$decision['action'], $decision['taken']], $reading->decisions ?? []));
    }

    public function test_every_ai_call_is_told_to_the_run_it_was_for(): void
    {
        $this->reads(['asks' => true, 'tells' => true, 'statements' => [['statement' => self::CLOSED, 'subject' => 'kantoor', 'valid_from' => null]]]);
        Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['statement' => 'Je hebt 25 vakantiedagen per jaar.', 'embedding' => $this->fakeVector('Je hebt 25 vakantiedagen per jaar.', (int) config('knowledge.embeddings.dimensions')), 'embedding_model' => config('knowledge.embeddings.model')]));

        $this->interpret($this->email());

        Tenancy::for($this->account, function (): void {
            $kind = fn (string $step) => AiUsageRecord::query()->with('run')->where('step', $step)->get()->map(fn (AiUsageRecord $record) => $record->run?->kind)->unique()->values()->all();

            $this->assertSame([RunKind::Read], $kind('mail_classify'));
            $this->assertSame([RunKind::Answer], $kind('mail_answer'));
            $this->assertSame([RunKind::Learn], $kind('embed'));
            // A search has no subject of its own; it has a run.
            $this->assertSame(0, AiUsageRecord::query()->whereNull('run_id')->count());
        });
    }

    public function test_when_sending_goes_wrong_the_same_answer_goes_out_later_without_asking_again(): void
    {
        $this->knows();
        $this->fakeMailAi(answer: $this->answers());
        Http::fake(fn () => throw new RuntimeException('Gmail is down.'));
        $email = $this->email();

        try {
            $this->interpret($email);
            $this->fail('Sending should have thrown.');
        } catch (RuntimeException) {
        }

        $read = Tenancy::for($this->account, fn () => new Interpreted($email));
        $this->assertTrue(Tenancy::for($this->account, fn () => $read->run?->worked_at !== null), 'The mail itself was read.');
        $this->assertSame('Je hebt 25 vakantiedagen per jaar.', $read->answer);
        $this->assertSame(RunStatus::Failed, Tenancy::for($this->account, fn () => $email->answerRun()->sole()->status));

        // The retry of the answer alone: the reply that was logged goes.
        Http::swap(new Factory);
        $this->fakeGmailSend();
        Tenancy::for($this->account, fn () => AnswerFromMail::dispatchSync($email->answerRun()->sole()->id));

        $read = Tenancy::for($this->account, fn () => new Interpreted($email));
        $this->assertSame(ReplyStatus::Sent, $read->reply_status);
        $this->assertSame(RunStatus::Done, $read->run?->status);
        EmailClassifier::assertPromptedTimes(1);
        QuestionAnswerer::assertPromptedTimes(1);
    }

    public function test_when_learning_goes_wrong_the_mail_is_not_taken_for_read(): void
    {
        $this->knows(self::CLOSED.' Vorig jaar ook.');
        $this->tells(self::CLOSED);
        FactConflictChecker::fake(fn () => throw new RuntimeException('Provider down'));
        $email = $this->email(['content_text' => 'Let op: '.self::CLOSED.' Geef het door aan je team, dan weet iedereen het op tijd.']);

        try {
            $this->interpret($email);
            $this->fail('Learning should have thrown.');
        } catch (RuntimeException) {
        }

        Tenancy::for($this->account, function () use ($email): void {
            $this->assertSame(RunStatus::Failed, $email->readRun()->sole()->status);
            // A forward of it must still be news.
            $this->assertSame(0, EmailFingerprint::query()->count());
            $this->assertFalse(Email::query()->whereKey($email->id)->wasRead()->exists());
        });

        // Again on its own, without reading the mail again.
        $this->tells(self::CLOSED);
        Tenancy::for($this->account, fn () => LearnFromMail::dispatchSync($email->learnRun()->sole()->id));

        Tenancy::for($this->account, function () use ($email): void {
            $this->assertSame(RunStatus::ActionRequired, $email->readRun()->sole()->status);
            $this->assertGreaterThan(0, EmailFingerprint::query()->count());
        });
        EmailClassifier::assertPromptedTimes(1);
    }

    public function test_a_failed_second_reading_leaves_what_the_first_proposed(): void
    {
        $this->tells(self::CLOSED);
        $email = $this->email();
        $first = $this->interpret($email);

        EmailClassifier::fake(fn () => throw new RuntimeException('Provider down'));

        try {
            $this->interpret($email, force: true);
        } catch (RuntimeException) {
        }

        Tenancy::for($this->account, function () use ($email, $first): void {
            $this->assertSame(RunStatus::Failed, $email->readRun()->sole()->status);
            $this->assertSame([self::CLOSED], KnowledgeFact::query()->where('status', FactStatus::Proposed)->pluck('statement')->all());

            // And it can still be decided on.
            app(StatementReview::class)->approve(Statement::query()->findOrFail($first->statementModels[0]->id), $this->admin);
            $this->assertSame(FactStatus::Supplementary, KnowledgeFact::query()->sole()->status);
        });
    }

    public function test_reading_again_keeps_what_was_decided(): void
    {
        $this->tells(self::CLOSED, 'Parkeren kan in garage Noord.');
        $email = $this->email();
        $first = $this->interpret($email);

        Tenancy::for($this->account, function () use ($first): void {
            app(StatementReview::class)->approve($first->statementModels[0], $this->admin);
            app(StatementReview::class)->reject($first->statementModels[1], $this->admin);
        });

        $again = $this->interpret($email, force: true);

        $this->assertSame([StatementReviewStatus::Approved, StatementReviewStatus::Rejected], array_map(fn (Statement $statement) => $statement->review, $again->statementModels));
        $this->assertSame($this->admin->id, $again->statementModels[0]->reviewed_by_user_id);
        $this->assertFalse($again->needs_review);

        Tenancy::for($this->account, function () use ($email): void {
            // Once in the knowledge base, and the one turned down is not back.
            $this->assertSame([self::CLOSED], KnowledgeFact::query()->pluck('statement')->all());
            // The first reading is history.
            $this->assertSame(2, Run::query()->where('email_id', $email->id)->where('kind', RunKind::Learn)->count());
            $this->assertSame(1, Run::query()->where('email_id', $email->id)->where('kind', RunKind::Learn)->current()->count());
        });
    }

    public function test_a_second_reading_with_nothing_to_learn_withdraws_what_was_proposed(): void
    {
        $this->tells(self::CLOSED);
        $email = $this->email();
        $this->interpret($email);

        $this->fakeMailAi(['intent' => 'other', 'question' => '']);
        $this->interpret($email, force: true);

        Tenancy::for($this->account, function () use ($email): void {
            $this->assertSame(0, KnowledgeFact::query()->count());
            $this->assertNull($email->learnRun()->first());
            $this->assertSame(RunOutcome::NoAction, $email->readRun()->sole()->outcome);
        });
    }

    public function test_a_reply_goes_out_once_whatever_run_asks(): void
    {
        $this->knows();
        $this->fakeMailAi(answer: $this->answers());
        $email = $this->email();
        $this->interpret($email);
        $this->interpret($email, force: true);

        $this->assertSame(1, $this->gmailSendCount());
        $this->assertSame(1, Tenancy::for($this->account, fn () => OutboundMail::query()->count()));

        // Held back by the rules, it may go once they allow it.
        Tenancy::for($this->account, fn () => OutboundMail::query()->sole()->forceFill(['status' => OutboundMailStatus::Skipped])->save());
        $this->interpret($email, force: true);
        $this->assertSame(2, $this->gmailSendCount());
    }

    public function test_a_reply_that_cannot_go_is_logged_with_why(): void
    {
        $this->knows();
        $this->fakeMailAi(answer: $this->answers());
        $nobody = $this->interpret($this->email(['from_email' => null]));

        $this->assertSame(ReplyStatus::Blocked, $nobody->reply_status);
        $this->assertSame('no_recipient', Tenancy::for($this->account, fn () => OutboundMail::query()->sole()->skip_reason?->value));
        Http::assertNothingSent();
    }

    public function test_a_mail_left_alone_costs_nothing(): void
    {
        $this->fakeMailAi();
        $email = $this->email();
        Tenancy::for($this->account, fn () => $email->forceFill(['skip_reason' => EmailSkipReason::SenderNotAllowed])->save());

        $read = $this->interpret($email);

        $this->assertNull($read->run);
        EmailClassifier::assertNeverPrompted();
        $this->assertSame(0, Tenancy::for($this->account, fn () => Run::query()->count() + AiUsageRecord::query()->count()));
    }

    public function test_a_job_from_before_runs_still_reads_a_mail(): void
    {
        $this->fakeMailAi(['intent' => 'other', 'question' => '']);
        $email = $this->email();
        $job = Tenancy::for($this->account, fn () => new InterpretEmail($email->id));

        // As it was serialised then: without what was added since.
        $old = (new \ReflectionClass(InterpretEmail::class))->newInstanceWithoutConstructor();
        foreach (['emailId', 'force', 'messageKey', 'tenantAccountId'] as $property) {
            $old->{$property} = $job->{$property};
        }

        dispatch_sync($old);

        $this->assertTrue(Tenancy::for($this->account, fn () => (new Interpreted($email))->wasRead()));
    }

    public function test_what_waits_is_queued_again(): void
    {
        Queue::fake();

        $waiting = Tenancy::for($this->account, function (): Email {
            $left = $this->email(['provider_message_id' => 'left']);
            $left->forceFill(['skip_reason' => EmailSkipReason::Automated])->save();
            Run::factory()->learning(DocumentVersion::factory()->create())->create(['status' => RunStatus::Queued]);

            return $this->email();
        });

        $this->artisan('runs:resume')->assertSuccessful();

        Queue::assertPushed(ProcessDocumentVersion::class, 1);
        Queue::assertPushed(InterpretEmail::class, 1);
        Queue::assertPushed(InterpretEmail::class, fn (InterpretEmail $job): bool => $job->emailId === $waiting->id
            && $job->mode === InterpretationMode::Addressed
            && $job->access === SenderAccess::LearnAndAnswer);
    }

    private function knows(string $statement = 'Je hebt 25 vakantiedagen per jaar.'): void
    {
        Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create([
            'statement' => $statement,
            'embedding' => $this->fakeVector($statement, (int) config('knowledge.embeddings.dimensions')),
            'embedding_model' => config('knowledge.embeddings.model'),
        ]));
    }

    private function answers(): \Closure
    {
        return fn (): array => ['answered' => true, 'answer' => 'Je hebt 25 vakantiedagen per jaar.', 'sources' => ['F1'], 'confidence' => 0.9];
    }

    /**
     * @param  array<string, mixed>  $reading
     */
    private function reads(array $reading): void
    {
        $this->fakeMailAi($reading, answer: $this->answers());
    }

    private function tells(string ...$statements): void
    {
        $this->fakeMailAi(['intent' => 'information', 'question' => '', 'statements' => array_map(
            fn (string $statement): array => ['statement' => $statement, 'subject' => 'kantoor', 'valid_from' => null],
            $statements,
        )]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function email(array $attributes = []): Email
    {
        return Tenancy::for($this->account, fn () => Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'provider_thread_id' => 'thread-1',
            'message_id_header' => '<'.($attributes['provider_message_id'] ?? 'original').'@mail.gmail.com>',
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'source' => 'push',
            'content_text' => 'Hoeveel vakantiedagen heb ik?',
            ...$attributes,
        ]));
    }

    private function interpret(Email $email, bool $force = false): Interpreted
    {
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($email->id, $force));

        return Tenancy::for($this->account, fn () => new Interpreted($email));
    }
}
