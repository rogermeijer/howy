<?php

namespace Tests\Feature\Mail;

use App\Enums\AttachmentDecision;
use App\Enums\ProcessingStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\SenderAccess;
use App\Facades\Tenancy;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Account;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Gmail\GmailClient;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Review\DocumentReview;
use App\Services\Runs\RunPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Fixtures\GmailFixtures;
use Tests\TestCase;

/**
 * Turning a file down goes for that time. It is put before a person again
 * when someone means it: mailed to Howy itself, its mail read again, or asked
 * for by hand. Only copied along, it stays out, and is said to be so.
 */
class TurnedDownAttachmentTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private const string PDF = '%PDF-1.4 verlofregeling 2027';

    private Account $account;

    private Mailbox $mailbox;

    private User $admin;

    private User $roger;

    /** The mail it first came with. */
    private Email $first;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result((string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'))),
        ]);
        Http::fake([
            GmailClient::BASE_URL.'/messages/*/attachments/att-export' => Http::response(['data' => GmailFixtures::encode(self::PDF.' opnieuw bewaard')]),
            GmailClient::BASE_URL.'/messages/*/attachments/*' => Http::response(['data' => GmailFixtures::encode(self::PDF)]),
        ]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->create(['email_address' => 'kennis@noordkade.nl']));
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->roger = User::factory()->withAccount($this->account)->create(['name' => 'Roger']);
        $this->fakeKnowledgeAi();
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);

        $this->first = $this->email('m1', [$this->pdf()]);
        $this->interpret($this->first);
        Tenancy::for($this->account, fn () => app(DocumentReview::class)->reject(DocumentVersion::query()->sole(), $this->roger));
        // From here on the classifier has no say in it.
        $this->classifierSays([]);
    }

    public function test_mailed_to_howy_again_it_is_put_before_a_person_again(): void
    {
        $again = $this->email('again', [$this->pdf('verlof.pdf')], ['provider_thread_id' => 'thread-2']);
        $this->interpret($again);

        Tenancy::for($this->account, function () use ($again) {
            $version = DocumentVersion::query()->sole();

            $this->assertSame(ProcessingStatus::Review, $version->displayStatus());
            $this->assertTrue($version->sections()->exists());
            Storage::disk('knowledge')->assertExists($version->path);
            $this->assertSame(AttachmentDecision::New, $again->attachmentDecisions()->sole()->decision);
            $this->assertSame($again->readRun?->id, $version->currentRun?->root_id);
            $this->assertSame(RunStatus::ActionRequired, $again->readRun?->status);

            // The run that was turned down stays as it was.
            $old = Run::query()->whereNotNull('superseded_at')->where('document_version_id', $version->id)->sole();
            $this->assertSame(RunOutcome::Rejected, $old->outcome);
            $this->assertSame($this->first->readRun?->id, $old->root_id);
        });

        // Known by its file: nothing is judged that was judged before.
        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'known="Verlofregeling 2027 v1"'));

        $this->actingAs($this->admin)
            ->get(route('knowledge.contributions.show', Tenancy::for($this->account, fn () => $again->readRun?->id)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.waits', true)
                ->where('contribution.documents.0.turnedDown.by', 'Roger')
                ->has('contribution.documents.0.turnedDown.at'));

        // It is asked on the other mail's page now; the first one leads there.
        $this->actingAs($this->admin)
            ->get(route('knowledge.contributions.show', Tenancy::for($this->account, fn () => $this->first->readRun?->id)))
            ->assertRedirect(route('knowledge.contributions.show', Tenancy::for($this->account, fn () => $again->readRun?->id)));
        $this->actingAs($this->admin)
            ->get(route('emails.show', $this->first))
            ->assertInertia(fn (Assert $page) => $page->where('messages.0.attachments.0.document.status', 'review')->where('messages.0.attachments.0.canAdd', false));
    }

    public function test_approved_after_all_it_is_in_the_knowledge_base(): void
    {
        $this->interpret($this->email('again', [$this->pdf()], ['provider_thread_id' => 'thread-2']));

        Tenancy::for($this->account, function () {
            app(DocumentReview::class)->approve($version = DocumentVersion::query()->sole(), $this->admin);

            $this->assertTrue($version->refresh()->isApproved());
            $this->assertSame($version->id, $version->document->current_version_id);
        });
    }

    public function test_only_copied_along_it_stays_out_and_is_said_to_be(): void
    {
        $copied = $this->copied('copied', [$this->pdf()]);
        $this->interpret($copied);

        Tenancy::for($this->account, function () use ($copied) {
            $this->assertSame(ProcessingStatus::Rejected, DocumentVersion::query()->sole()->displayStatus());
            $this->assertSame(AttachmentDecision::Rejected, $copied->attachmentDecisions()->sole()->standing());
            $this->assertSame(RunOutcome::Rejected, $copied->readRun?->outcome);
        });

        $this->actingAs($this->admin)
            ->get(route('emails.show', $copied))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.attachments.0.decision', 'rejected')
                ->where('messages.0.attachments.0.canAdd', true)
                ->where('messages.0.attachments.0.document.keptOut.by', 'Roger')
                ->where('messages.0.runs.0.details.reading.attachments.0.keptOut.by', 'Roger')
                ->where('messages.0.runs.0.details.reading.attachments.0.canAdd', true));
    }

    public function test_an_administrator_has_it_processed_anyway(): void
    {
        $copied = $this->copied('copied', [$this->pdf()]);
        $this->interpret($copied);
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)->post(route('emails.attachments.store', [$copied, 0]))->assertForbidden();
        $this->actingAs($this->admin)->post(route('emails.attachments.store', [$copied, 0]))->assertRedirect();

        Tenancy::for($this->account, function () use ($copied) {
            $version = DocumentVersion::query()->sole();

            $this->assertSame(ProcessingStatus::Review, $version->displayStatus());
            $this->assertSame($this->admin->id, $version->currentRun?->triggered_by_user_id);
            $this->assertSame($copied->readRun?->id, $version->currentRun->root_id);
        });

        // Asked twice, it is there already.
        $this->actingAs($this->admin)->post(route('emails.attachments.store', [$copied, 0]))->assertRedirect();
        $this->assertSame(1, Tenancy::for($this->account, fn () => Run::query()->current()->whereNotNull('document_version_id')->count()));
    }

    public function test_its_mail_read_again_asks_for_a_new_judgement(): void
    {
        $copied = $this->copied('copied', [$this->pdf()]);
        $this->interpret($copied);

        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($copied->id, force: true, userId: $this->admin->id));

        Tenancy::for($this->account, function () use ($copied) {
            $this->assertSame(ProcessingStatus::Review, DocumentVersion::query()->sole()->displayStatus());
            $this->assertSame(RunStatus::ActionRequired, $copied->readRun()->first()?->status);
        });

        // What waits is left as it is the next time.
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($copied->id, force: true, userId: $this->admin->id));
        $this->assertSame(1, Tenancy::for($this->account, fn () => Run::query()->current()->whereNotNull('document_version_id')->count()));
    }

    public function test_its_own_run_can_be_run_again(): void
    {
        $run = Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->currentRun()->firstOrFail());

        $this->actingAs($this->admin)->post(route('inbox.runs.rerun', $run))->assertRedirect();

        Tenancy::for($this->account, function () use ($run) {
            $this->assertSame(ProcessingStatus::Review, DocumentVersion::query()->sole()->displayStatus());
            $this->assertNotNull($run->refresh()->superseded_at);
        });
    }

    public function test_the_check_page_says_who_kept_it_out_and_offers_it_again(): void
    {
        $this->actingAs($this->admin)
            ->get(route('knowledge.contributions.show', Tenancy::for($this->account, fn () => $this->first->readRun?->id)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.waits', false)
                ->where('contribution.brought.0.state', 'rejected')
                ->where('contribution.brought.0.keptOut.by', 'Roger')
                ->where('contribution.brought.0.canAdd', true)
                ->where('contribution.brought.0.emailId', $this->first->id)
                ->where('contribution.brought.0.position', 0));
    }

    public function test_without_the_mailbox_it_cannot_be_fetched_again(): void
    {
        Tenancy::for($this->account, fn () => $this->first->update(['mailbox_id' => null]));

        $this->actingAs($this->admin)
            ->get(route('emails.show', $this->first))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.attachments.0.canAdd', false)
                ->where('messages.0.attachments.0.document.keptOut.by', 'Roger'));

        Tenancy::for($this->account, function () {
            $run = DocumentVersion::query()->sole()->currentRun()->firstOrFail();

            $this->assertFalse(app(RunPresenter::class)->canRerun($run));
        });
    }

    public function test_saved_again_it_is_known_by_its_text(): void
    {
        $copied = $this->copied('copied', [[...$this->pdf(), 'attachment_id' => 'att-export']]);
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);
        $this->interpret($copied);

        Tenancy::for($this->account, function () use ($copied) {
            $this->assertSame(AttachmentDecision::Rejected, $copied->attachmentDecisions()->sole()->standing());
            $this->assertSame(1, DocumentVersion::query()->count());
        });

        // Asked for, it is looked at like any other.
        $this->actingAs($this->admin)->post(route('emails.attachments.store', [$copied, 0]))->assertRedirect();

        Tenancy::for($this->account, function () use ($copied) {
            $version = $copied->attachmentDecisions()->sole()->documentVersion;

            $this->assertSame(ProcessingStatus::Review, $version?->displayStatus());
            $this->assertSame(2, DocumentVersion::query()->count());
        });
    }

    public function test_from_a_sender_howy_may_not_learn_from_it_stays_out(): void
    {
        $again = $this->email('again', [$this->pdf()], ['provider_thread_id' => 'thread-2']);
        $this->interpret($again, SenderAccess::Answer);

        Tenancy::for($this->account, function () use ($again) {
            $this->assertSame(ProcessingStatus::Rejected, DocumentVersion::query()->sole()->displayStatus());
            $this->assertSame(AttachmentDecision::Rejected, $again->attachmentDecisions()->sole()->standing());
        });
    }

    public function test_what_howy_left_out_by_itself_is_not_put_before_anyone(): void
    {
        Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->update(['rejection_reason' => 'Vervangen door versie 2.']));

        $again = $this->email('again', [$this->pdf()], ['provider_thread_id' => 'thread-2']);
        $this->interpret($again);

        $this->assertSame(ProcessingStatus::Rejected, Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->displayStatus()));

        $this->actingAs($this->admin)
            ->get(route('emails.show', $again))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.attachments.0.document.keptOut.reason', 'Vervangen door versie 2.')
                ->where('messages.0.attachments.0.canAdd', true));
    }

    public function test_taken_in_again_it_is_newer_than_what_came_after_it(): void
    {
        Tenancy::for($this->account, function () {
            $version = DocumentVersion::query()->sole();
            DocumentVersion::factory()->create(['document_id' => $version->document_id, 'version_number' => 2, 'approved_at' => now(), 'text_sha256' => null]);
        });

        $this->interpret($this->email('again', [$this->pdf()], ['provider_thread_id' => 'thread-2']));

        Tenancy::for($this->account, function () {
            $version = DocumentVersion::query()->whereNull('approved_at')->sole();

            $this->assertSame(3, $version->version_number);
            Storage::disk('knowledge')->assertExists($version->path);
        });
    }

    public function test_what_another_account_turned_down_is_new_here(): void
    {
        $ours = Account::factory()->create(['locale' => 'nl']);
        $mailbox = Tenancy::for($ours, fn () => Mailbox::factory()->create(['email_address' => 'kennis@zuidkade.nl']));
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);

        Tenancy::for($ours, function () use ($mailbox) {
            $email = $this->make('ours', [$this->pdf()], ['mailbox_id' => $mailbox->id, 'to' => [['name' => null, 'email' => 'kennis@zuidkade.nl']]]);
            InterpretEmail::dispatchSync($email->id);

            $version = DocumentVersion::query()->sole();
            $this->assertSame(ProcessingStatus::Review, $version->displayStatus());
            $this->assertNull($version->turnedDown());
            $this->assertSame(1, EmailAttachment::query()->count());
        });

        $this->assertSame(ProcessingStatus::Rejected, Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->displayStatus()));
        $this->actingAs(User::factory()->withAccount($ours)->create())
            ->post(route('emails.attachments.store', [$this->first, 0]))
            ->assertNotFound();
    }

    /**
     * @param  list<array{id: string, use: string, reason: string}>  $attachments
     */
    private function classifierSays(array $attachments): void
    {
        $this->fakeMailAi(['intent' => 'information', 'summary' => 'Tom stuurt de nieuwe verlofregeling.', 'statements' => [], 'attachments' => $attachments]);
    }

    /**
     * @return array{filename: string, mime_type: string, size: int, attachment_id: string, part_id: string, content_id: null, is_inline: false}
     */
    private function pdf(string $filename = 'Verlofregeling 2027.pdf'): array
    {
        return ['filename' => $filename, 'mime_type' => 'application/pdf', 'size' => 84_000, 'attachment_id' => 'att-'.md5($filename), 'part_id' => '1', 'content_id' => null, 'is_inline' => false];
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     */
    private function copied(string $id, array $attachments): Email
    {
        return $this->email($id, $attachments, [
            'provider_thread_id' => 'thread-'.$id,
            'to' => [['name' => null, 'email' => 'sanne@noordkade.nl']],
            'cc' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $attributes
     */
    private function email(string $id, array $attachments, array $attributes = []): Email
    {
        return Tenancy::for($this->account, fn () => $this->make($id, $attachments, ['mailbox_id' => $this->mailbox->id, ...$attributes]));
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $attributes
     */
    private function make(string $id, array $attachments, array $attributes): Email
    {
        return Email::factory()->create([
            'provider_message_id' => $id,
            'provider_thread_id' => 'thread-1',
            'message_id_header' => "<{$id}@mail.gmail.com>",
            'subject' => 'Verlof',
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'content_text' => "Bijgaand de nieuwe verlofregeling voor volgend jaar ({$id}), graag bekijken.",
            'attachments' => $attachments,
            'has_attachments' => true,
            ...$attributes,
        ]);
    }

    private function interpret(Email $email, ?SenderAccess $access = null): void
    {
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($email->id, access: $access));
    }
}
