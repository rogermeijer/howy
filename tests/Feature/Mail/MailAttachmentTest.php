<?php

namespace Tests\Feature\Mail;

use App\Enums\AttachmentDecision;
use App\Enums\KnowledgeOrigin;
use App\Enums\ProcessingStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Enums\SenderAccess;
use App\Enums\SourceKind;
use App\Facades\Tenancy;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeProfile;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Gmail\GmailClient;
use App\Services\Knowledge\Ai\Agents\DocumentFitJudge;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Review\DocumentReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Fixtures\GmailFixtures;
use Tests\Support\Interpreted;
use Tests\TestCase;

/**
 * An attachment is a document like an upload: one table, one check. A file
 * the knowledge base has is never processed again; the mail that sent it
 * again becomes one more source of it.
 */
class MailAttachmentTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private const string PDF = '%PDF-1.4 verlofregeling 2027';

    private Account $account;

    private Mailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result((string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'))),
        ]);
        Http::fake([
            GmailClient::BASE_URL.'/messages/*/attachments/*' => Http::response(['data' => GmailFixtures::encode(self::PDF), 'size' => strlen(self::PDF)]),
            GmailClient::BASE_URL.'/messages/send' => Http::response(['id' => 'reply-1', 'threadId' => 'thread-1']),
            GmailClient::BASE_URL.'/messages/reply-1*' => Http::response(['id' => 'reply-1', 'payload' => ['headers' => []]]),
        ]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->mailbox = Tenancy::for($this->account, fn () => Mailbox::factory()->create(['email_address' => 'kennis@noordkade.nl']));
        $this->fakeKnowledgeAi();
    }

    public function test_an_attachment_judged_to_be_knowledge_becomes_a_document_waiting_for_approval(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => 'De nieuwe verlofregeling.']]);

        $email = $this->email('m1', [$this->pdf()]);
        $this->interpret($email);

        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, '<attachment id="A1" type="pdf"')
            && str_contains($prompt->prompt, 'Verlofregeling 2027.pdf'));

        Tenancy::for($this->account, function () use ($email) {
            $version = DocumentVersion::query()->with('document')->sole();
            $this->assertSame('Verlofregeling 2027', $version->document->title);
            $this->assertSame(ProcessingStatus::Review, $version->displayStatus());
            $this->assertSame(hash('sha256', self::PDF), $version->sha256);
            $this->assertTrue($version->isFromMail());

            $source = DocumentSource::query()->sole();
            $this->assertSame(SourceKind::Mail, $source->kind);
            $this->assertSame($email->id, $source->email_id);
            $this->assertStringContainsString('De nieuwe verlofregeling.', (string) $source->context);

            $attachment = $email->attachmentDecisions()->sole();
            $this->assertSame(AttachmentDecision::New, $attachment->decision);
            $this->assertSame('De nieuwe verlofregeling.', $attachment->reason);
            $this->assertSame($version->id, $attachment->document_version_id);

            // Learned from in a run of its own, set off by the mail's, which
            // waits along with it.
            $run = $version->currentRun()->sole();
            $read = $email->readRun()->sole();
            $this->assertSame($read->id, $run->parent_id);
            $this->assertSame(RunTrigger::Attachment, $run->trigger);
            $this->assertSame(RunStatus::ActionRequired, $run->status);
            $this->assertSame(RunStatus::ActionRequired, $read->status);

            // Its facts are proposed, like a mail's; the mail has no
            // statement waiting, and reads as having proposed something.
            $this->assertTrue($version->facts()->exists());
            $interpretation = (new Interpreted($email));
            $this->assertFalse($interpretation->needs_review);
            $this->assertSame(RunOutcome::Added, $interpretation->outcome);
        });
    }

    public function test_of_several_attachments_each_is_judged_on_its_own(): void
    {
        $xml = (string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'));
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::sequence()->push(Process::result($xml))->push(Process::result(str_replace('Noordkade', 'Zuidkade', $xml))),
        ]);
        Http::swap(new Factory);
        Http::fake([
            GmailClient::BASE_URL.'/messages/*/attachments/att-ours' => Http::response(['data' => GmailFixtures::encode(self::PDF)]),
            GmailClient::BASE_URL.'/messages/*/attachments/att-theirs' => Http::response(['data' => GmailFixtures::encode('%PDF-1.4 van een ander')]),
        ]);
        Tenancy::for($this->account, fn () => KnowledgeProfile::create(['text' => 'De kennisbank van Noordkade (info@noordkade.nl).', 'origin' => KnowledgeOrigin::Manual]));
        $this->classifierSays([
            ['id' => 'A1', 'use' => 'knowledge', 'reason' => 'De verlofregeling.'],
            ['id' => 'A2', 'use' => 'knowledge', 'reason' => 'Een privacy policy.'],
        ]);
        DocumentFitJudge::fake(fn (string $prompt): array => str_contains($prompt, 'file="privacy.pdf"')
            ? ['verdict' => 'misfit', 'reason' => 'Van Zuidkade, niet van Noordkade.', 'unfitting_section_ids' => []]
            : ['verdict' => 'fits', 'reason' => 'Van Noordkade.', 'unfitting_section_ids' => []]);

        $email = $this->email('m1', [
            [...$this->pdf(), 'attachment_id' => 'att-ours'],
            [...$this->pdf('privacy.pdf'), 'attachment_id' => 'att-theirs', 'part_id' => '2'],
        ]);
        $this->interpret($email);

        // The classifier knows what the knowledge base is about, addresses left out.
        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, "<knowledge_base>\nDe kennisbank van Noordkade [email])"));

        $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('emails.show', $email))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.attachments.0.document.misfit', null)
                ->where('messages.0.attachments.1.document.misfit.verdict', 'misfit')
                ->where('messages.0.attachments.1.document.misfit.reason', 'Van Zuidkade, niet van Noordkade.'));
    }

    public function test_the_mailed_document_waits_in_the_approvals(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);
        $email = $this->email('m1', [$this->pdf()]);
        $this->interpret($email);

        $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('knowledge.approvals'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('groups.0.mail.emailId', $email->id)
                ->where('groups.0.documents.0.title', 'Verlofregeling 2027')
                ->where('groups.0.documents.0.sources.0.emailId', $email->id)
                ->has('groups.0.statements', 0));
    }

    public function test_an_attachment_judged_not_to_be_knowledge_stays_out(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'ignore', 'reason' => 'Een factuur.']]);

        $email = $this->email('m1', [$this->pdf('Factuur 2026-118.pdf')]);
        $this->interpret($email);

        Tenancy::for($this->account, function () use ($email) {
            $this->assertSame(0, Document::query()->count());
            $attachment = $email->attachmentDecisions()->sole();
            $this->assertSame(AttachmentDecision::Ignored, $attachment->decision);
            $this->assertSame('Een factuur.', $attachment->reason);
            $this->assertSame(RunOutcome::NoAction, (new Interpreted($email))->outcome);
        });
    }

    public function test_attachments_from_a_sender_howy_may_only_answer_stay_out(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => 'De nieuwe verlofregeling.']]);

        $email = $this->email('m1', [$this->pdf()]);
        $this->interpret($email, SenderAccess::Answer);

        Tenancy::for($this->account, function () use ($email) {
            $this->assertSame(0, Document::query()->count());
            // Undecided, so an administrator can still add it by hand.
            $this->assertNull($email->attachmentDecisions()->sole()->decision);
            $this->assertSame(RunOutcome::NoAction, (new Interpreted($email))->outcome);
        });
    }

    public function test_a_file_sent_again_maps_the_new_thread_to_the_existing_document(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);
        $this->interpret($this->email('m1', [$this->pdf()]));

        // Forwarded in a thread of its own, under another name.
        $forward = $this->email('fwd', [$this->pdf('verlof (1).pdf')], ['provider_thread_id' => 'thread-fwd', 'subject' => 'Fwd: Verlof', 'content_text' => 'Zie bijlage, dit is de regeling waar ik het over had.']);
        $this->interpret($forward);

        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'known="Verlofregeling 2027 v1"'));

        Tenancy::for($this->account, function () use ($forward) {
            $this->assertSame(1, DocumentVersion::query()->count());
            $this->assertSame(2, DocumentSource::query()->count());
            $this->assertTrue(DocumentSource::query()->where('email_id', $forward->id)->where('filename', 'verlof (1).pdf')->exists());
            $this->assertSame(AttachmentDecision::Known, $forward->attachmentDecisions()->sole()->decision);
            $this->assertSame(RunOutcome::Duplicate, (new Interpreted($forward))->outcome);
        });

        // Read once: the pipeline ran for the first copy only.
        Process::assertRanTimes(fn ($process) => str_contains(implode(' ', (array) $process->command), 'pdftohtml'), 1);
    }

    public function test_a_rejected_file_sent_again_stays_rejected(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'knowledge', 'reason' => '']]);
        $this->interpret($this->email('m1', [$this->pdf()]));
        Tenancy::for($this->account, fn () => app(DocumentReview::class)->reject(DocumentVersion::query()->sole()));

        $again = $this->email('again', [$this->pdf()], ['provider_thread_id' => 'thread-2']);
        $this->interpret($again);

        Tenancy::for($this->account, function () use ($again) {
            $this->assertSame(ProcessingStatus::Rejected, DocumentVersion::query()->sole()->displayStatus());
            $this->assertSame(AttachmentDecision::Known, $again->attachmentDecisions()->sole()->decision);
            $this->assertFalse((new Interpreted($again))->needs_review);
        });
    }

    public function test_what_cannot_be_read_is_set_aside_without_downloading(): void
    {
        $this->classifierSays([]);

        $email = $this->email('m1', [
            ['filename' => 'logo.png', 'mime_type' => 'image/png', 'size' => 4_000, 'attachment_id' => 'att-logo', 'part_id' => '2', 'content_id' => 'logo', 'is_inline' => true],
            ['filename' => 'archief.zip', 'mime_type' => 'application/zip', 'size' => 90_000, 'attachment_id' => 'att-zip', 'part_id' => '3', 'content_id' => null, 'is_inline' => false],
            ['filename' => 'video.pdf', 'mime_type' => 'application/pdf', 'size' => 40_000_000, 'attachment_id' => 'att-big', 'part_id' => '4', 'content_id' => null, 'is_inline' => false],
            ['filename' => 'Origineel.eml', 'mime_type' => 'message/rfc822', 'size' => 9_000, 'attachment_id' => 'att-eml', 'part_id' => '5', 'content_id' => null, 'is_inline' => false],
        ]);
        $this->interpret($email);

        $this->assertSame(
            [AttachmentDecision::Decorative, AttachmentDecision::Unsupported, AttachmentDecision::TooLarge, AttachmentDecision::Forwarded],
            Tenancy::for($this->account, fn () => (new Interpreted($email))->attachments),
        );
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/attachments/'));
    }

    public function test_an_administrator_adds_an_ignored_attachment_by_hand(): void
    {
        $this->classifierSays([['id' => 'A1', 'use' => 'ignore', 'reason' => '']]);
        $email = $this->email('m1', [$this->pdf()]);
        $this->interpret($email);

        $admin = User::factory()->withAccount($this->account)->create();
        $this->actingAs($admin)
            ->post(route('emails.attachments.store', [$email, 0]))
            ->assertRedirect();

        Tenancy::for($this->account, function () use ($email) {
            $version = DocumentVersion::query()->sole();
            $this->assertSame(ProcessingStatus::Review, $version->displayStatus());
            $this->assertSame(AttachmentDecision::New, $email->attachmentDecisions()->sole()->decision);
        });
    }

    public function test_only_administrators_add_attachments(): void
    {
        $email = $this->email('m1', [$this->pdf()]);
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)->post(route('emails.attachments.store', [$email, 0]))->assertForbidden();
        $this->actingAs(User::factory()->withAccount($this->account)->create())->post(route('emails.attachments.store', [$email, 9]))->assertNotFound();
    }

    public function test_an_attachment_opens_or_downloads_for_everyone_in_the_account(): void
    {
        $email = $this->email('m1', [
            $this->pdf(),
            ['filename' => 'pagina.html', 'mime_type' => 'text/html', 'size' => 90, 'attachment_id' => 'att-html', 'part_id' => '2', 'content_id' => null, 'is_inline' => false],
        ]);
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $shown = $this->actingAs($member)->get(route('emails.attachments.show', [$email, 0]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline', (string) $shown->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $shown->streamedContent());

        $downloaded = $this->get(route('emails.attachments.show', [$email, 0, 'download' => 1]))->assertOk();
        $this->assertStringStartsWith('attachment', (string) $downloaded->headers->get('Content-Disposition'));

        // What a sender made up never runs here.
        $page = $this->get(route('emails.attachments.show', [$email, 1]))->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', (string) $page->headers->get('Content-Disposition'));

        $this->get(route('emails.attachments.show', [$email, 9]))->assertNotFound();
        $this->actingAs(User::factory()->withAccount()->create())->get(route('emails.attachments.show', [$email, 0]))->assertNotFound();
    }

    public function test_a_script_that_calls_itself_a_document_is_not_kept(): void
    {
        $this->classifierSays([]);
        Http::swap(new Factory);
        Http::fake([
            GmailClient::BASE_URL.'/messages/*/attachments/*' => Http::response(['data' => GmailFixtures::encode('<?php system($_GET["c"]);')]),
            GmailClient::BASE_URL.'/messages/send' => Http::response(['id' => 'reply-1', 'threadId' => 'thread-1']),
        ]);
        $email = $this->email('m1', [
            $this->pdf('rapport.pdf'),
            ['filename' => 'shell.php', 'mime_type' => 'application/pdf', 'size' => 90, 'attachment_id' => 'att-php', 'part_id' => '2', 'content_id' => null, 'is_inline' => false],
            ['filename' => 'shell.php', 'mime_type' => 'application/x-php', 'size' => 90, 'attachment_id' => 'att-php2', 'part_id' => '3', 'content_id' => null, 'is_inline' => false],
        ]);
        $this->interpret($email);

        // Nor by hand.
        $this->actingAs(User::factory()->withAccount($this->account)->create())->post(route('emails.attachments.store', [$email, 0]))->assertRedirect();

        Tenancy::for($this->account, function () use ($email): void {
            $this->assertSame([AttachmentDecision::Unsupported, AttachmentDecision::Unsupported, AttachmentDecision::Unsupported], (new Interpreted($email))->attachments);
            $this->assertSame(0, DocumentVersion::query()->count());
        });
        $this->assertSame([], Storage::disk('knowledge')->allFiles());
        Process::assertNothingRan();

        // Only ever a download, and never as what it is.
        $response = $this->get(route('emails.attachments.show', [$email, 2]))->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_what_is_served_cannot_be_run_stored_or_misnamed(): void
    {
        $email = $this->email('m1', [
            ['filename' => "map/plan\u{202E}gnp.exe", 'mime_type' => 'image/png', 'size' => 90, 'attachment_id' => 'att-1', 'part_id' => '1', 'content_id' => null, 'is_inline' => false],
        ]);

        $response = $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('emails.attachments.show', [$email, 0]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('map-plangnp.exe', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_an_attachment_of_a_mailbox_that_is_gone_cannot_be_fetched(): void
    {
        $email = $this->email('m1', [$this->pdf()], ['mailbox_id' => null]);

        $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('emails.attachments.show', [$email, 0]))
            ->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_an_image_the_mail_carries_stands_in_the_mail_and_not_under_it(): void
    {
        $image = fn (string $name, string $id): array => ['filename' => $name, 'mime_type' => 'image/png', 'size' => 4_000, 'attachment_id' => 'att-'.$id, 'part_id' => $id, 'content_id' => $id, 'is_inline' => false];
        $email = $this->email('m1', [$image('icon.png', 'icon@x'), $this->pdf(), $image('los.png', 'los')], [
            'body_html' => '<table><tr><td><img src="cid:icon@x"></td></tr></table>',
            'content_html' => '<p>Kijk <img src="cid:icon%40x" alt="Icoon" /> en <img src="cid:weg" alt="Weg" /></p>',
        ]);

        $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('emails.show', $email))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.contentHtml', '<p>Kijk <img src="'.route('emails.attachments.show', [$email, 0]).'" alt="Icoon" /> en </p>')
                ->where('messages.0.contentLayout', fn (string $layout): bool => str_contains($layout, 'src="'.route('emails.attachments.show', [$email, 0]).'"'))
                ->has('messages.0.attachments', 2)
                ->where('messages.0.attachments.0.index', 1)
                ->where('messages.0.attachments.0.canView', true)
                ->where('messages.0.attachments.0.canFetch', true)
                ->where('messages.0.attachments.1.filename', 'los.png'));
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
     * @param  array<string, mixed>  $attributes
     */
    private function email(string $id, array $attachments, array $attributes = []): Email
    {
        return Tenancy::for($this->account, fn () => Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'provider_message_id' => $id,
            'provider_thread_id' => 'thread-1',
            'message_id_header' => "<{$id}@mail.gmail.com>",
            'subject' => 'Verlof',
            'from_name' => 'Tom Bakker',
            'from_email' => 'tom@haarlem.nl',
            'to' => [['name' => null, 'email' => 'kennis@noordkade.nl']],
            'content_text' => 'Bijgaand de nieuwe verlofregeling voor volgend jaar, graag opnemen in de kennisbank.',
            'attachments' => $attachments,
            'has_attachments' => true,
            ...$attributes,
        ]));
    }

    private function interpret(Email $email, ?SenderAccess $access = null): void
    {
        Tenancy::for($this->account, fn () => InterpretEmail::dispatchSync($email->id, access: $access));
    }
}
