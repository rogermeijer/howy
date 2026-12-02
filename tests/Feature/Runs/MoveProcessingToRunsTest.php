<?php

namespace Tests\Feature\Runs;

use App\Enums\AttachmentDecision;
use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\FactStatus;
use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\SourceKind;
use App\Enums\StatementReviewStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\Answer;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that moved what was done with mail and documents to runs, on
 * rows as they were.
 */
class MoveProcessingToRunsTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private Mailbox $mailbox;

    private User $admin;

    private int $nextId = 500;

    protected function setUp(): void
    {
        parent::setUp();

        // The tables as they were, gone again with the test's transaction.
        Schema::create('email_interpretations', function (Blueprint $table) {
            $table->id();
            foreach (['account_id', 'email_id'] as $column) {
                $table->unsignedBigInteger($column);
            }
            foreach (['status', 'mode', 'sender_access', 'intent', 'outcome', 'summary', 'language', 'question', 'answer', 'answer_gaps', 'reply_status', 'reply_text', 'reply_provider_message_id', 'rating', 'rating_note', 'error'] as $column) {
                $table->text($column)->nullable();
            }
            foreach (['intent_confidence', 'answer_confidence'] as $column) {
                $table->decimal($column, 3, 2)->nullable();
            }
            foreach (['citations', 'statements', 'reply_recipients', 'sender_feedback'] as $column) {
                $table->json($column)->nullable();
            }
            foreach (['replied_at', 'rated_at', 'processed_at', 'created_at', 'updated_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
        });
        Schema::create('document_processing_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('document_version_id');
            $table->string('step');
            $table->string('status');
            $table->unsignedSmallInteger('attempts')->default(1);
            foreach (['started_at', 'finished_at', 'created_at', 'updated_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->text('error')->nullable();
            $table->string('provider_batch_id')->nullable();
            $table->json('meta')->nullable();
        });
        Schema::table('document_versions', function (Blueprint $table) {
            $table->string('status', 20)->default('queued');
            $table->text('error')->nullable();
            $table->index(['account_id', 'status']);
        });

        $this->account = Account::factory()->create();
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->create());
    }

    public function test_an_answered_mail_becomes_its_reading_and_its_answer(): void
    {
        $email = $this->email();
        $id = $this->interpretation($email, [
            'intent' => 'question', 'outcome' => 'answered', 'question' => 'Hoeveel dagen?', 'answer' => '25.', 'answer_confidence' => 0.9,
            'answer_gaps' => 'Parttimers.', 'rating' => 'valuable', 'rated_at' => now(), 'reply_status' => 'sent', 'reply_text' => 'Je hebt er 25.',
            'reply_recipients' => json_encode(['tom@haarlem.nl', 'anna@noordkade.nl']), 'reply_provider_message_id' => 'gm-1', 'replied_at' => now(),
        ]);
        Tenancy::for($this->account, fn () => AiUsageRecord::query()->create(['subject_type' => 'email', 'subject_id' => $email->id, 'step' => 'mail_answer', 'provider' => 'openai', 'model' => 'm']));

        $this->migrate();

        Tenancy::for($this->account, function () use ($email, $id): void {
            $read = $email->readRun()->sole();
            $this->assertSame([RunStatus::Done, RunOutcome::Answered], [$read->status, $read->outcome]);

            // Rating links in mails already sent hold this id.
            $answer = Answer::query()->findOrFail($id);
            $this->assertSame(['25.', 'Parttimers.', 'valuable'], [$answer->answer, $answer->gaps, $answer->rating?->value]);
            $this->assertSame($read->id, $answer->run->parent_id);

            // From before mail was logged: its entry, sent.
            $reply = OutboundMail::query()->where('email_id', $email->id)->sole();
            $this->assertSame([OutboundMailStatus::Sent, 'tom@haarlem.nl', ['anna@noordkade.nl'], $answer->run_id], [$reply->status, $reply->recipient, $reply->cc, $reply->run_id]);

            $this->assertSame($answer->run_id, AiUsageRecord::query()->sole()->run_id);

            // A new answer never takes the id of an old interpretation.
            $this->assertGreaterThan($id, Answer::factory()->create()->id);
        });
    }

    public function test_statements_become_rows_with_who_decided_and_what_the_sender_asked(): void
    {
        $email = $this->email();
        $fact = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['status' => FactStatus::Proposed]));
        $theirs = Tenancy::for(Account::factory()->create(), fn () => KnowledgeFact::factory()->create());

        $this->interpretation($email, ['intent' => 'information', 'outcome' => 'added', 'statements' => json_encode([
            $this->statement('Eén.', ['fact_id' => $fact->id, 'review' => 'pending']),
            $this->statement('Twee.', ['fact_id' => 999999, 'review' => 'approved', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()->toIso8601String()]),
            $this->statement('Drie.', ['verdict' => 'conflict', 'existing_fact_id' => $theirs->id, 'existing_statement' => 'Wat anders.', 'review' => 'rejected']),
        ]), 'sender_feedback' => json_encode([['statement' => 1, 'choice' => 'correct', 'correction' => 'Beter zo.', 'at' => now()->toIso8601String(), 'handled_at' => null]])]);

        $this->migrate();

        Tenancy::for($this->account, function () use ($email, $fact): void {
            $run = $email->learnRun()->sole();
            $statements = $run->statements;

            $this->assertSame(['Eén.', 'Twee.', 'Drie.'], $statements->pluck('statement')->all());
            $this->assertSame([StatementReviewStatus::Pending, StatementReviewStatus::Approved, StatementReviewStatus::Rejected], $statements->pluck('review')->all());
            // Gone, or of another account: the reference goes, what it said stays.
            $this->assertSame([$fact->id, null, null], $statements->pluck('fact_id')->all());
            $this->assertNull($statements[2]->existing_fact_id);
            $this->assertSame('Wat anders.', $statements[2]->existing_statement);
            $this->assertSame($this->admin->id, $statements[1]->reviewed_by_user_id);
            $this->assertTrue($statements[1]->hasOpenRequest());
            $this->assertSame('Beter zo.', $statements[1]->sender_correction);

            $this->assertSame(RunStatus::ActionRequired, $run->status);
            $this->assertSame(RunStatus::ActionRequired, $email->readRun()->sole()->status);
            $this->assertNotNull($run->waitingStep(RunStepType::ConfirmStatements));
            $this->assertNotNull($run->waitingStep(RunStepType::ConfirmSenderRequest));
        });
    }

    public function test_mail_left_alone_gets_its_reason_and_no_run(): void
    {
        $read = $this->email(['message_id_header' => '<same@x>']);
        $this->interpretation($read, ['outcome' => 'no_action', 'intent' => 'other']);

        $ignored = $this->email();
        $this->interpretation($ignored, ['status' => 'skipped', 'sender_access' => 'ignore']);
        $copied = $this->email();
        $this->interpretation($copied, ['status' => 'skipped', 'sender_access' => 'answer', 'mode' => 'copied']);
        $twin = $this->email(['message_id_header' => '<same@x>', 'mailbox_id' => Tenancy::for($this->account, fn () => Mailbox::factory()->create(['email_address' => 'tweede@noordkade.nl'])->id)]);
        $this->interpretation($twin, ['status' => 'skipped']);
        $known = $this->email();
        $this->interpretation($known, ['outcome' => 'duplicate', 'intent' => null, 'citations' => json_encode([['type' => 'email', 'id' => $read->id, 'title' => 'x']])]);
        $automated = $this->email();
        $imported = $this->email(['source' => EmailSource::Import]);

        $this->migrate();

        Tenancy::for($this->account, function () use ($ignored, $copied, $twin, $known, $automated, $imported, $read): void {
            $this->assertSame(
                [EmailSkipReason::SenderNotAllowed, EmailSkipReason::CopiedNotLearning, EmailSkipReason::ReadElsewhere, EmailSkipReason::NothingNew, EmailSkipReason::NotRead, null],
                array_map(fn (Email $email): ?EmailSkipReason => $email->refresh()->skip_reason, [$ignored, $copied, $twin, $known, $automated, $imported]),
            );
            $this->assertSame([$read->id], $twin->skip_reference_ids);
            $this->assertSame([$read->id], $known->skip_reference_ids);
            $this->assertSame(1, Run::query()->count());
            $this->assertSame(0, OutboundMail::query()->count());
        });
    }

    public function test_versions_keep_their_state_and_steps_and_hang_under_the_mail_that_brought_them(): void
    {
        $email = $this->email(['attachments' => [
            ['filename' => 'a.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'attachment_id' => 'x', 'part_id' => '2', 'sha256' => str_repeat('a', 64), 'decision' => 'new'],
            ['filename' => 'b.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'attachment_id' => 'y', 'part_id' => '3'],
        ]]);
        $this->interpretation($email, ['intent' => 'other', 'outcome' => 'added']);

        $versions = Tenancy::for($this->account, fn () => collect(['ready', 'review', 'failed', 'rejected', 'extracting', 'enriching'])
            ->mapWithKeys(fn (string $status): array => [$status => DocumentVersion::factory()->create(['approved_at' => $status === 'ready' ? now() : null])]));

        foreach ($versions as $status => $version) {
            DB::table('document_versions')->where('id', $version->id)->update(['status' => $status, 'error' => in_array($status, ['failed', 'rejected'], true) ? 'Waarom.' : null]);
            DB::table('document_processing_steps')->insert(['account_id' => $this->account->id, 'document_version_id' => $version->id, 'step' => 'embed', 'status' => 'succeeded', 'meta' => '{"embedded": 3}']);
        }

        // Its batch is out.
        DB::table('document_processing_steps')->insert(['account_id' => $this->account->id, 'document_version_id' => $versions['enriching']->id, 'step' => 'enrich', 'status' => 'running', 'provider_batch_id' => 'batch_1']);
        Tenancy::for($this->account, fn () => DocumentSource::query()->create(['document_id' => $versions['review']->document_id, 'document_version_id' => $versions['review']->id, 'kind' => SourceKind::Mail, 'email_id' => $email->id, 'filename' => 'a.pdf']));

        $this->migrate();

        Tenancy::for($this->account, function () use ($versions, $email): void {
            $status = fn (string $was): ?ProcessingStatus => DocumentVersion::query()->findOrFail($versions[$was]->id)->displayStatus();

            $this->assertSame(ProcessingStatus::Ready, $status('ready'));
            $this->assertSame(ProcessingStatus::Review, $status('review'));
            $this->assertSame(ProcessingStatus::Failed, $status('failed'));
            $this->assertSame(ProcessingStatus::Rejected, $status('rejected'));
            // Was underway: waits to be started again. A batch that is out goes on.
            $this->assertSame(ProcessingStatus::Queued, $status('extracting'));
            $this->assertSame(ProcessingStatus::Enriching, $status('enriching'));

            $this->assertSame('Waarom.', DocumentVersion::query()->findOrFail($versions['rejected']->id)->rejection_reason);
            $this->assertSame(['embedded' => 3, 'settled' => true], DocumentVersion::query()->findOrFail($versions['ready']->id)->currentRun?->steps->first()?->meta);

            $mailed = DocumentVersion::query()->findOrFail($versions['review']->id)->currentRun;
            $this->assertSame([RunTrigger::Attachment, $email->readRun()->sole()->id], [$mailed?->trigger, $mailed?->parent_id]);
            $this->assertSame(RunStatus::ActionRequired, $email->readRun()->sole()->status);

            // Decisions are off the mail's own list.
            $decision = $email->attachmentDecisions()->sole();
            $this->assertSame([0, AttachmentDecision::New], [$decision->position, $decision->decision]);
            $this->assertArrayNotHasKey('decision', $email->refresh()->attachments[0] ?? []);
            $this->assertSame('a.pdf', $email->attachments[0]['filename'] ?? null);
        });
    }

    public function test_a_reply_that_never_went_is_never_put_in_line_to_be_sent(): void
    {
        foreach (['waiting' => OutboundMailStatus::Failed, 'failed' => OutboundMailStatus::Failed, 'blocked' => OutboundMailStatus::Skipped] as $was => $expected) {
            $email = $this->email();
            $this->interpretation($email, ['intent' => 'question', 'outcome' => 'answered', 'question' => 'x', 'answer' => 'y', 'reply_status' => $was, 'reply_text' => 'y']);
            $expectations[$email->id] = $expected;
        }

        $this->migrate();

        Tenancy::for($this->account, function () use ($expectations): void {
            $this->assertSame(0, OutboundMail::query()->where('status', OutboundMailStatus::Pending)->count());

            foreach ($expectations as $email => $expected) {
                $reply = OutboundMail::query()->where('email_id', $email)->sole();
                $this->assertSame([OutboundMailKind::Answer, $expected], [$reply->kind, $reply->status]);
            }
        });
    }

    public function test_every_row_stays_in_its_own_account(): void
    {
        $other = Account::factory()->create();
        $theirs = Tenancy::for($other, fn () => Email::factory()->create(['mailbox_id' => Mailbox::factory()->create(['email_address' => 'x@elders.nl'])->id]));
        $this->interpretation($theirs, ['intent' => 'information', 'outcome' => 'added', 'statements' => json_encode([$this->statement('Van hen.', ['review' => 'pending'])])]);

        $this->migrate();

        Tenancy::for($this->account, fn () => $this->assertSame(0, Run::query()->count()));
        Tenancy::for($other, function (): void {
            $this->assertSame(2, Run::query()->count());
            $this->assertSame('Van hen.', Run::query()->where('kind', RunKind::Learn)->sole()->statements()->sole()->statement);
        });
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_02_110000_move_processing_to_runs.php'))->up();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function email(array $attributes = []): Email
    {
        return Tenancy::for($this->account, fn () => Email::factory()->create(['mailbox_id' => $this->mailbox->id, 'source' => EmailSource::Push, 'from_email' => 'tom@haarlem.nl', ...$attributes]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function interpretation(Email $email, array $attributes): int
    {
        DB::table('email_interpretations')->insert([
            'id' => $this->nextId,
            'account_id' => $email->account_id,
            'email_id' => $email->id,
            'status' => 'done',
            'mode' => 'addressed',
            'sender_access' => 'learn_answer',
            'reply_status' => 'none',
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);

        return $this->nextId++;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function statement(string $text, array $attributes): array
    {
        return [
            'statement' => $text, 'subject' => 'kantoor', 'valid_from' => null, 'verdict' => 'new', 'fact_id' => null, 'existing_fact_id' => null,
            'existing_statement' => null, 'explanation' => null, 'flag' => null, 'from_history' => false, 'review' => null, 'reviewed_by' => null, 'reviewed_at' => null,
            ...$attributes,
        ];
    }
}
