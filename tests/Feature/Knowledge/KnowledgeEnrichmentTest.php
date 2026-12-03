<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactStatus;
use App\Enums\KnowledgeOrigin;
use App\Enums\ProcessingStatus;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Enums\TopicReview;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\RunStep;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\ContextLineWriter;
use App\Services\Knowledge\Ai\Agents\SectionEnricher;
use App\Services\Knowledge\Ai\Agents\TopicSummarizer;
use App\Services\Knowledge\Ai\Agents\TopicTreeProposer;
use App\Services\Knowledge\Enrichment\TopicSummaryWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\ApprovesDocuments;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

class KnowledgeEnrichmentTest extends TestCase
{
    use ApprovesDocuments, FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private User $admin;

    private string $xml;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->xml = (string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'));
    }

    public function test_sections_get_summaries_and_facts_and_land_in_folders(): void
    {
        $this->upload($this->xml, 'v1');

        Tenancy::for($this->account, function () {
            $version = DocumentVersion::query()->sole();
            $this->assertSame(ProcessingStatus::Ready, $version->displayStatus());

            $section = DocumentSection::query()->where('heading', '3 Ziekmelding')->sole();
            $this->assertSame('Samenvatting van 3 Ziekmelding.', $section->summary?->text);

            $fact = KnowledgeFact::query()->where('section_id', $section->id)->sole();
            $this->assertSame('Regel uit 3 Ziekmelding.', $fact->statement);
            $this->assertSame('ziekmelding', $fact->subject);
            $this->assertSame(FactStatus::Core, $fact->status);
            $this->assertSame(2, $fact->page_from);
            $this->assertNotNull($fact->chunk_id);
            $this->assertCount(1024, $fact->embedding ?? []);

            $this->assertSame('Samenvatting van het document.', KnowledgeSummary::query()->where('summarizable_type', 'document_version')->sole()->text);

            // The tree was proposed (and marked new), and sections are filed in it.
            $personeel = KnowledgeTopic::query()->whereNull('parent_id')->where('name', 'Personeel')->sole();
            $ziekte = KnowledgeTopic::query()->where('name', 'Ziekte')->sole();
            $this->assertSame($personeel->id, $ziekte->parent_id);
            $this->assertSame(2, $ziekte->depth);
            $this->assertSame("{$personeel->id}.{$ziekte->id}", $ziekte->path);
            $this->assertSame(TopicReview::New, $ziekte->review_status);
            $this->assertTrue(KnowledgeTopicLink::query()->where('topic_id', $ziekte->id)->where('linkable_id', $section->id)->exists());

            // Overviews were written for every folder, bottom-up.
            $this->assertSame(0, KnowledgeTopic::query()->where('summary_stale', true)->count());
            $this->assertStringStartsWith('Overzicht:', (string) $ziekte->fresh()?->summary);

            $this->assertSame(StepStatus::Succeeded, RunStep::query()->where('step', RunStepType::Topics)->sole()->status);
        });
    }

    public function test_a_new_version_carries_over_what_did_not_change_and_expires_the_rest(): void
    {
        $this->upload($this->xml, 'v1');

        [$oldFact, $unchangedFact] = Tenancy::for($this->account, fn () => [
            KnowledgeFact::query()->whereHas('section', fn ($q) => $q->where('heading', '3 Ziekmelding'))->sole(),
            KnowledgeFact::query()->whereHas('section', fn ($q) => $q->where('heading', '2.1 Vakantiedagen'))->sole(),
        ]);

        $documentId = Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->document_id);
        $this->fakePoppler(str_replace('vóór 09:00 uur telefonisch', 'vóór 08:30 uur telefonisch', $this->xml));

        // Read again, the changed section states its rule differently.
        SectionEnricher::fake(function (string $prompt): array {
            preg_match('/Section: ([^\n]+)/', $prompt, $section);
            $heading = trim((string) last(explode(' › ', $section[1] ?? '')));

            return ['summary' => "Samenvatting van {$heading}.", 'facts' => [[
                'statement' => str_contains($prompt, '08:30') ? 'Ziekmelden gebeurt vóór 08:30 uur.' : "Regel uit {$heading}.",
                'subject' => mb_strtolower((string) preg_replace('/^[\d.]+\s*/', '', $heading)),
                'valid_from' => null,
                'confidence' => 0.9,
            ]]];
        })->preventStrayPrompts();

        $this->actingAs($this->admin)->post(route('knowledge.documents.versions.store', $documentId), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 v2'),
        ])->assertSessionHasNoErrors();

        // Only the changed section was sent for enrichment the second time.
        SectionEnricher::assertPrompted(fn ($prompt) => $prompt->contains('Section: Personeelshandboek Noordkade › 3 Ziekmelding') && $prompt->contains('08:30'));
        TopicTreeProposer::assertPromptedTimes(1);

        // While v2 waits for approval, v1's facts are what is known.
        Tenancy::for($this->account, function () use ($oldFact, $unchangedFact) {
            $this->assertSame(FactStatus::Core, $oldFact->refresh()->status);
            $this->assertSame(FactStatus::Core, $unchangedFact->refresh()->status);
            $this->assertNotSame(2, $unchangedFact->version->version_number);

            $v2 = DocumentVersion::query()->where('version_number', 2)->sole();
            $this->assertSame(ProcessingStatus::Review, $v2->displayStatus());
            $this->assertTrue(KnowledgeFact::query()->where('document_version_id', $v2->id)->get()->every(fn (KnowledgeFact $fact) => $fact->status === FactStatus::Proposed));
        });

        $this->approvePending($this->account, $this->admin);

        Tenancy::for($this->account, function () use ($oldFact, $unchangedFact) {
            $v2 = DocumentVersion::query()->where('version_number', 2)->sole();

            // Unchanged: same fact, moved to the new version.
            $unchangedFact->refresh();
            $this->assertSame($v2->id, $unchangedFact->document_version_id);
            $this->assertSame(FactStatus::Core, $unchangedFact->status);

            // Changed: the old fact expired and points to its successor.
            $oldFact->refresh();
            $this->assertSame(FactStatus::Expired, $oldFact->status);
            $this->assertNotNull($oldFact->valid_until);
            $successor = KnowledgeFact::query()->findOrFail($oldFact->superseded_by_id);
            $this->assertSame($v2->id, $successor->document_version_id);

            // Folder links came along for unchanged sections.
            $vacation = DocumentSection::query()->where('document_version_id', $v2->id)->where('heading', '2.1 Vakantiedagen')->sole();
            $this->assertTrue(KnowledgeTopicLink::query()->where('linkable_id', $vacation->id)->exists());
            $this->assertSame('Samenvatting van 2.1 Vakantiedagen.', $vacation->summary?->text);

            $enrich = RunStep::query()->whereHas('run', fn ($query) => $query->where('document_version_id', $v2->id))->where('step', RunStepType::Enrich)->sole();
            $this->assertSame(1, $enrich->meta['requests'] ?? null);
        });
    }

    public function test_non_core_documents_get_summaries_but_no_facts(): void
    {
        $this->upload($this->xml, 'manual', isCore: false);

        Tenancy::for($this->account, function () {
            $this->assertSame(0, KnowledgeFact::query()->count());
            $this->assertGreaterThan(0, KnowledgeSummary::query()->where('summarizable_type', 'document_section')->count());
        });
    }

    public function test_a_manual_folder_link_is_never_removed_by_ai(): void
    {
        $this->upload($this->xml, 'v1');

        Tenancy::for($this->account, function () {
            $manual = KnowledgeTopic::factory()->create(['name' => 'Handmatig', 'origin' => KnowledgeOrigin::Manual]);
            $section = DocumentSection::query()->where('heading', '4 Onkosten')->sole();
            KnowledgeTopicLink::create(['topic_id' => $manual->id, 'linkable_type' => 'document_section', 'linkable_id' => $section->id, 'origin' => KnowledgeOrigin::Manual]);
        });

        $documentId = Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->document_id);
        $this->fakePoppler(str_replace('€ 0,23 per kilometer', '€ 0,25 per kilometer', $this->xml));
        $this->actingAs($this->admin)->post(route('knowledge.documents.versions.store', $documentId), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 v2'),
        ]);
        $this->approvePending($this->account, $this->admin);

        Tenancy::for($this->account, fn () => $this->assertTrue(
            KnowledgeTopicLink::query()->where('origin', KnowledgeOrigin::Manual)->exists(),
        ));
    }

    public function test_a_short_section_is_its_own_summary_and_costs_no_call(): void
    {
        config(['knowledge.enrichment.verbatim_max_tokens' => 5000]);

        // Facts are not taken from it, so there is nothing left to ask.
        $this->upload($this->xml, 'manual', isCore: false);

        SectionEnricher::assertNeverPrompted();

        Tenancy::for($this->account, function () {
            $section = DocumentSection::query()->with(['summary', 'chunks'])->where('heading', '3 Ziekmelding')->sole();

            $this->assertSame($section->chunks->pluck('content')->implode("\n\n"), $section->summary?->text);
            $this->assertSame('text', $section->summary?->model);
            $this->assertSame(0, RunStep::query()->where('step', RunStepType::Enrich)->sole()->meta['requests']);
            $this->assertGreaterThan(0, RunStep::query()->where('step', RunStepType::Enrich)->sole()->meta['own_summaries']);
        });
    }

    public function test_a_short_section_of_a_core_document_is_asked_for_its_facts_only(): void
    {
        config(['knowledge.enrichment.verbatim_max_tokens' => 5000]);

        $this->upload($this->xml, 'v1');

        SectionEnricher::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'return an empty summary'));

        Tenancy::for($this->account, function () {
            $section = DocumentSection::query()->with(['summary', 'chunks'])->where('heading', '3 Ziekmelding')->sole();

            $this->assertSame($section->chunks->pluck('content')->implode("\n\n"), $section->summary?->text);
            $this->assertSame('Regel uit 3 Ziekmelding.', KnowledgeFact::query()->where('section_id', $section->id)->sole()->statement);
        });
    }

    public function test_a_document_in_another_language_is_summarised_however_short(): void
    {
        config(['knowledge.enrichment.verbatim_max_tokens' => 5000]);

        $this->upload($this->xml, 'manual', isCore: false, language: 'en');

        // Its own words are not in the language summaries are written in.
        Tenancy::for($this->account, fn () => $this->assertSame(
            'Samenvatting van 3 Ziekmelding.',
            DocumentSection::query()->where('heading', '3 Ziekmelding')->sole()->summary?->text,
        ));
    }

    public function test_a_folder_keeps_its_overview_while_its_material_is_the_same(): void
    {
        $this->upload($this->xml, 'v1');

        $asked = 0;
        TopicSummarizer::fake(function () use (&$asked): array {
            $asked++;

            return ['summary' => 'Opnieuw geschreven.'];
        });

        Tenancy::for($this->account, function () use (&$asked) {
            $writer = app(TopicSummaryWriter::class);
            $ziekte = KnowledgeTopic::query()->where('name', 'Ziekte')->sole();
            $before = $ziekte->summary;

            // Stale, but nothing it is written from changed: no call.
            KnowledgeTopic::query()->update(['summary_stale' => true]);
            $writer->refreshStale();

            $this->assertSame(0, $asked);
            $this->assertSame(0, KnowledgeTopic::query()->where('summary_stale', true)->count());
            $this->assertSame($before, $ziekte->refresh()->summary);

            // A fact of it changes: that folder is written again, and the one
            // above it, whose material is its subfolders' overviews.
            KnowledgeFact::query()->whereHas('section', fn ($q) => $q->where('heading', '3 Ziekmelding'))->sole()->update(['statement' => 'Ziekmelden gebeurt vóór 08:30 uur.']);
            KnowledgeTopic::query()->update(['summary_stale' => true]);
            $writer->refreshStale();

            $this->assertSame(2, $asked);
            $this->assertSame('Opnieuw geschreven.', $ziekte->refresh()->summary);
        });
    }

    public function test_context_lines_can_be_left_out(): void
    {
        config(['knowledge.chunking.context_lines' => 'off']);

        $this->upload($this->xml, 'v1');

        ContextLineWriter::assertNeverPrompted();

        Tenancy::for($this->account, function () {
            $this->assertSame(StepStatus::Skipped, RunStep::query()->where('step', RunStepType::Contextualize)->sole()->status);
            $this->assertSame(0, KnowledgeChunk::query()->whereNotNull('context')->count());
            $this->assertSame(0, KnowledgeChunk::query()->whereNull('embedding')->count());
        });
    }

    private function fakePoppler(string $xml): void
    {
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result($xml),
        ]);
    }

    private function upload(string $xml, string $body, bool $isCore = true, string $language = 'nl'): void
    {
        $this->fakePoppler($xml);

        $this->actingAs($this->admin)->post(route('knowledge.documents.store'), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 '.$body),
            'type' => 'handbook',
            'is_core' => $isCore,
            'language' => $language,
        ])->assertSessionHasNoErrors();

        $this->approvePending($this->account, $this->admin);
    }
}
