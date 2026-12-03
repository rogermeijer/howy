<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactSourceKind;
use App\Enums\FactStatus;
use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\FinishEnrichment;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopicLink;
use App\Models\RunStep;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\DocumentSummarizer;
use App\Services\Knowledge\Ai\Agents\SectionEnricher;
use App\Services\Knowledge\Ai\AiGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use RuntimeException;
use Tests\Concerns\ApprovesDocuments;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * Processing a version again pays only for what was not there yet: a section
 * that reads the same keeps its summary, its folders and its facts. Reading
 * it anew is asked for on purpose, and replaces what was there.
 */
class ReprocessTest extends TestCase
{
    use ApprovesDocuments, FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Sleep::fake();
        $this->fakeKnowledgeAi();
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result((string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'))),
        ]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_a_published_version_processed_again_keeps_what_reads_the_same(): void
    {
        $document = $this->upload($this->account, $this->admin);

        $before = Tenancy::for($this->account, fn () => [
            'facts' => KnowledgeFact::query()->orderBy('id')->pluck('statement', 'id')->all(),
            'summaries' => KnowledgeSummary::query()->where('summarizable_type', 'document_section')->count(),
            'links' => KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->count(),
            'sections' => DocumentSection::query()->pluck('id')->all(),
        ]);
        $this->assertNotEmpty($before['facts']);

        // Anything asked again would fail the run.
        SectionEnricher::fake(fn () => throw new RuntimeException('asked again'));
        DocumentSummarizer::fake(fn () => throw new RuntimeException('asked again'));

        $this->reprocess($document);

        Tenancy::for($this->account, function () use ($before): void {
            $sections = DocumentSection::query()->pluck('id')->all();
            $this->assertEmpty(array_intersect($before['sections'], $sections));

            $facts = KnowledgeFact::query()->with('sources')->orderBy('id')->get();
            $this->assertSame($before['facts'], $facts->pluck('statement', 'id')->all());

            foreach ($facts as $fact) {
                $this->assertContains($fact->status, FactStatus::live());
                $this->assertContains($fact->section_id, $sections);
                $this->assertNotNull($fact->chunk_id);
                $this->assertSame([$fact->section_id], $fact->sources->pluck('section_id')->all());
            }

            $this->assertSame($before['summaries'], KnowledgeSummary::query()->where('summarizable_type', 'document_section')->whereIn('summarizable_id', $sections)->count());
            $this->assertSame($before['summaries'], KnowledgeSummary::query()->where('summarizable_type', 'document_section')->count());
            $this->assertSame($before['links'], KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->whereIn('linkable_id', $sections)->count());

            $run = DocumentVersion::query()->sole()->currentRun;
            $this->assertSame(count($sections), $run->steps->firstWhere('step', RunStepType::Structure)->meta['kept_sections']);
            $this->assertSame(0, $run->steps->firstWhere('step', RunStepType::Enrich)->meta['requests']);
        });
    }

    public function test_interpreting_a_published_version_again_replaces_its_facts(): void
    {
        $document = $this->upload($this->account, $this->admin);
        $before = Tenancy::for($this->account, fn () => KnowledgeFact::query()->pluck('id')->all());

        $this->reworded();
        $this->reprocess($document, afresh: true);

        Tenancy::for($this->account, function () use ($before): void {
            $live = KnowledgeFact::query()->whereIn('status', FactStatus::live())->get();

            // One set of facts, not the old one and the new one next to it.
            $this->assertCount(count($before), $live);
            $this->assertTrue($live->every(fn (KnowledgeFact $fact): bool => str_starts_with($fact->statement, 'Opnieuw gelezen: ') && $fact->section_id !== null));
            $this->assertSame(count($before), KnowledgeFact::query()->whereKey($before)->where('status', FactStatus::Expired)->count());
            $this->assertSame('Opnieuw.', KnowledgeSummary::query()->where('summarizable_type', 'document_section')->firstOrFail()->text);

            $step = DocumentVersion::query()->sole()->currentRun->steps->firstWhere('step', RunStepType::Structure);
            $this->assertSame(count($before), $step->meta['expired_facts']);
            $this->assertArrayNotHasKey('kept_sections', $step->meta);
        });
    }

    public function test_read_anew_a_section_with_a_fact_someone_set_aside_keeps_what_it_has(): void
    {
        $document = $this->upload($this->account, $this->admin);

        $aside = Tenancy::for($this->account, function (): KnowledgeFact {
            $fact = KnowledgeFact::query()->orderBy('id')->firstOrFail();
            $fact->update(['status' => FactStatus::Ignored, 'ignored_at' => now(), 'ignored_by_user_id' => $this->admin->id, 'ignored_from' => FactStatus::Core->value]);

            return $fact;
        });

        $this->reworded();
        $this->reprocess($document, afresh: true);

        Tenancy::for($this->account, function () use ($aside): void {
            $kept = $aside->fresh();

            // What it said does not come back in other words, counting again.
            $this->assertSame(FactStatus::Ignored, $kept->status);
            $this->assertNotNull($kept->section_id);
            $this->assertSame([$kept->id], KnowledgeFact::query()->where('section_id', $kept->section_id)->pluck('id')->all());
            $this->assertStringStartsWith('Samenvatting van ', KnowledgeSummary::query()->where('summarizable_type', 'document_section')->where('summarizable_id', $kept->section_id)->sole()->text);
            $this->assertTrue(KnowledgeFact::query()->whereIn('status', FactStatus::live())->exists());
        });
    }

    public function test_what_an_earlier_run_left_without_a_section_makes_way(): void
    {
        $document = $this->upload($this->account, $this->admin);

        // As it was before sections kept their facts: read again, the old
        // facts lost their section and stayed next to the new ones.
        $left = Tenancy::for($this->account, function (): KnowledgeFact {
            $version = DocumentVersion::query()->sole();

            return KnowledgeFact::create([
                'source_type' => 'document_version',
                'source_id' => $version->id,
                'document_id' => $version->document_id,
                'document_version_id' => $version->id,
                'statement' => 'Hetzelfde, in andere woorden.',
                'status' => FactStatus::Core,
                'content_hash' => hash('sha256', 'hetzelfde, in andere woorden.'),
                'search_config' => 'dutch',
            ]);
        });

        $this->reprocess($document);

        Tenancy::for($this->account, function () use ($left): void {
            $this->assertSame(FactStatus::Expired, $left->fresh()->status);
            $this->assertSame(0, KnowledgeFact::query()->whereIn('status', FactStatus::live())->whereNull('section_id')->count());
            $this->assertTrue(KnowledgeFact::query()->whereIn('status', FactStatus::live())->exists());
        });
    }

    public function test_read_anew_a_fact_a_mail_states_too_stays(): void
    {
        $document = $this->upload($this->account, $this->admin);

        $fact = Tenancy::for($this->account, function (): KnowledgeFact {
            $fact = KnowledgeFact::query()->orderBy('id')->firstOrFail();
            $fact->sources()->create(['kind' => FactSourceKind::Mail, 'email_id' => Email::factory()->create()->id, 'title' => 'Zoals afgesproken']);

            return $fact;
        });

        $this->reworded();
        $this->reprocess($document, afresh: true);

        Tenancy::for($this->account, function () use ($fact): void {
            $fact = $fact->fresh();

            $this->assertContains($fact->status, FactStatus::live());
            $this->assertSame('email', $fact->source_type);
            $this->assertNull($fact->document_version_id);
            $this->assertSame([FactSourceKind::Mail], $fact->sources()->pluck('kind')->all());
        });
    }

    public function test_marked_as_a_core_document_since_it_is_read_for_its_facts(): void
    {
        $document = $this->upload($this->account, $this->admin, core: false);
        Tenancy::for($this->account, fn () => $this->assertSame(0, KnowledgeFact::query()->count()));

        $this->actingAs($this->admin)->patch(route('knowledge.documents.update', $document), ['type' => 'handbook', 'is_core' => true, 'language' => 'nl'])->assertSessionHasNoErrors();
        $this->reprocess($document);

        Tenancy::for($this->account, fn () => $this->assertTrue(KnowledgeFact::query()->whereIn('status', FactStatus::live())->exists()));
    }

    public function test_another_accounts_document_is_left_alone(): void
    {
        $other = Account::factory()->create(['locale' => 'nl']);
        $this->upload($other, User::factory()->withAccount($other)->create());
        $theirs = Tenancy::for($other, fn () => KnowledgeFact::query()->orderBy('id')->get(['id', 'statement', 'status', 'section_id'])->toArray());
        $summaries = Tenancy::for($other, fn () => KnowledgeSummary::query()->orderBy('id')->pluck('text', 'summarizable_id')->all());

        $document = $this->upload($this->account, $this->admin);
        $this->reworded();
        $this->reprocess($document, afresh: true);

        Tenancy::for($other, function () use ($theirs, $summaries): void {
            $this->assertSame($theirs, KnowledgeFact::query()->orderBy('id')->get(['id', 'statement', 'status', 'section_id'])->toArray());
            $this->assertSame($summaries, KnowledgeSummary::query()->orderBy('id')->pluck('text', 'summarizable_id')->all());
        });

        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', Tenancy::for($other, fn () => Document::query()->sole()->id)))->assertNotFound();
    }

    public function test_finishing_tried_again_does_not_ask_for_the_summary_twice(): void
    {
        $this->upload($this->account, $this->admin);
        DocumentSummarizer::fake(fn () => throw new RuntimeException('asked again'));

        Tenancy::for($this->account, function (): void {
            $version = DocumentVersion::query()->sole();
            FinishEnrichment::dispatchSync($version->id, $version->currentRun->id);

            $this->assertSame('Samenvatting van het document.', $version->summary()->sole()->text);
        });
    }

    public function test_a_call_that_gets_no_connection_is_asked_once_more(): void
    {
        $calls = 0;
        DocumentSummarizer::fake(function () use (&$calls): array {
            if (++$calls === 1) {
                throw ProviderConnectionException::forProvider('openai');
            }

            return ['summary' => 'Bij de tweede keer.'];
        });

        Tenancy::for($this->account, function (): void {
            $this->assertSame(['summary' => 'Bij de tweede keer.'], app(AiGateway::class)->structured(new DocumentSummarizer, 'Document', 'summary'));
            $this->assertSame(['failed', 'succeeded'], AiUsageRecord::query()->orderBy('id')->pluck('status')->all());
        });

        // A second time it is the job's to deal with.
        DocumentSummarizer::fake(fn () => throw ProviderConnectionException::forProvider('openai'));
        $this->expectException(ProviderConnectionException::class);

        Tenancy::for($this->account, fn () => app(AiGateway::class)->structured(new DocumentSummarizer, 'Document', 'summary'));
    }

    private function upload(Account $account, User $admin, bool $core = true): Document
    {
        $this->actingAs($admin)->post(route('knowledge.documents.store'), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 '.$account->id),
            'type' => 'handbook',
            'is_core' => $core,
            'language' => 'nl',
        ])->assertSessionHasNoErrors();

        $this->approvePending($account, $admin);

        return Tenancy::for($account, fn () => Document::query()->sole());
    }

    private function reprocess(Document $document, bool $afresh = false): void
    {
        $this->actingAs($this->admin)
            ->post(route('knowledge.documents.reprocess', $document), $afresh ? ['afresh' => true] : [])
            ->assertRedirect();

        Tenancy::for($this->account, fn () => $this->assertNull(RunStep::query()->whereNotNull('error')->value('error')));
    }

    /**
     * Read again, the same sections come out worded differently.
     */
    private function reworded(): void
    {
        SectionEnricher::fake(function (string $prompt): array {
            preg_match('/Section: ([^\n]+)/', $prompt, $section);

            return ['summary' => 'Opnieuw.', 'facts' => [['statement' => 'Opnieuw gelezen: '.trim($section[1] ?? '').'.', 'subject' => 'x', 'valid_from' => null, 'confidence' => 0.9]]];
        })->preventStrayPrompts();
    }
}
