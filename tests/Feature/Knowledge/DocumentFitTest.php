<?php

namespace Tests\Feature\Knowledge;

use App\Enums\KnowledgeFit;
use App\Enums\KnowledgeOrigin;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeProfile;
use App\Models\RunStep;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\DocumentFitJudge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use RuntimeException;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * A document that waits for approval is held against what the knowledge base
 * is about. It decides nothing: the reviewer is warned, and confirms.
 */
class DocumentFitTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private User $admin;

    private string $xml;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();
        $this->xml = (string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'));
        $this->fakePoppler($this->xml);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_with_nothing_to_hold_it_against_a_document_is_not_judged(): void
    {
        $this->upload('v1');

        DocumentFitJudge::assertNeverPrompted();
        Tenancy::for($this->account, function () {
            $this->assertNull(DocumentVersion::query()->sole()->fit);
            $this->assertSame(StepStatus::Skipped, RunStep::query()->where('step', RunStepType::Fit)->sole()->status);
        });
    }

    public function test_a_document_that_does_not_belong_is_flagged_wherever_it_waits(): void
    {
        $this->profile('De kennisbank van Wendel Software, maker van WendelHR.');
        $this->judgeSays('misfit', 'Dit is van Noordkade; de kennisbank gaat over Wendel.', all: true);

        $document = $this->upload('v1');

        DocumentFitJudge::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'De kennisbank van Wendel Software, maker van WendelHR.')
            && str_contains($prompt->prompt, 'written_by="an administrator"')
            && str_contains($prompt->prompt, 'Samenvatting van het document.')
            && str_contains($prompt->prompt, '9 new, 0 already known, 0 contradict')
            && ! str_contains($prompt->prompt, '<documents>'));

        $this->actingAs($this->admin)->get(route('knowledge.contributions.show', $this->runOf($document)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.documents.0.misfit.verdict', 'misfit')
                ->where('contribution.documents.0.misfit.reason', 'Dit is van Noordkade; de kennisbank gaat over Wendel.')
                ->where('contribution.documents.0.misfit.sections', 11)
                ->where('contribution.documents.0.misfit.unfitting', 11)
                ->has('contribution.documents.0.misfit.headings', 10)
                // Suggested to be left out, as a whole.
                ->where('contribution.documents.0.suggestion', 'omit')
                ->where('contribution.documents.0.leftOut', true)
                ->where('contribution.counts.in', 0)
                ->where('contribution.counts.documentsOut', 1));

        $this->get(route('knowledge.documents.show', $document))
            ->assertInertia(fn (Assert $page) => $page->where('waiting.misfit.verdict', 'misfit'));

        $this->get(route('knowledge.approvals'))
            ->assertInertia(fn (Assert $page) => $page->where('contributions.0.documents.0.misfit', KnowledgeFit::Misfit->label()));

        $run = Tenancy::for($this->account, fn () => DocumentVersion::query()->sole()->currentRun()->sole());
        $this->get(route('inbox.runs.show', $run))
            ->assertOk()
            ->assertSee('Dit is van Noordkade');
    }

    public function test_a_document_that_belongs_says_nothing(): void
    {
        $this->profile();
        $document = $this->upload('v1');

        $this->assertSame(KnowledgeFit::Fits, $this->version()->knowledgeFit());
        $this->actingAs($this->admin)->get(route('knowledge.contributions.show', $this->runOf($document)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.documents.0.misfit', null)
                ->where('contribution.documents.0.suggestion', 'add'));
    }

    public function test_a_document_that_does_not_belong_is_left_out_unless_someone_takes_it_in(): void
    {
        $this->profile();
        $this->judgeSays('misfit', 'Van een ander bedrijf.');
        $document = $this->upload('v1');

        // Leaving out a document cannot be undone, so that is confirmed.
        $this->approve($document)->assertSessionHasErrors('confirmed');
        $this->assertNull($this->version()->rejected_at);

        $this->chooseOnPage($this->admin, $this->runOf($document), ["d{$this->version()->id}" => 'add'])->assertSessionHasNoErrors();
        $this->approve($document)->assertSessionHasNoErrors();
        $this->assertNotNull($this->version()->approved_at);
    }

    public function test_left_out_as_suggested_it_is_turned_down(): void
    {
        $this->profile();
        $this->judgeSays('misfit', 'Van een ander bedrijf.');
        $document = $this->upload('v1');

        $this->approve($document, ['confirmed' => true])->assertSessionHasNoErrors();

        $this->assertNotNull($this->version()->rejected_at);
        $this->assertNull($this->version()->approved_at);
    }

    public function test_a_doubt_is_a_warning_not_a_hurdle(): void
    {
        $this->profile();
        $this->judgeSays('doubtful', 'Het noemt geen organisatie.');
        $document = $this->upload('v1');

        $this->assertSame('doubtful', $this->version()->misfit()['verdict'] ?? null);
        $this->approve($document)->assertSessionHasNoErrors();
        $this->assertNotNull($this->version()->approved_at);
    }

    public function test_a_judgement_that_fails_leaves_the_document_reviewable(): void
    {
        $this->profile();
        DocumentFitJudge::fake(fn () => throw new RuntimeException('HTTP request returned status code 500'));

        $document = $this->upload('v1');

        $this->assertNull($this->version()->fit);
        $this->assertTrue(Tenancy::for($this->account, fn () => $this->version()->awaitsApproval()));
        $this->approve($document)->assertSessionHasNoErrors();
    }

    public function test_what_the_model_makes_up_is_left_out(): void
    {
        $this->profile();
        DocumentFitJudge::fake(fn (): array => ['verdict' => 'doubtful', 'reason' => 'Twijfel.', 'unfitting_section_ids' => [999999]]);
        $this->upload('v1');

        $this->assertSame(0, $this->version()->fit['unfitting'] ?? null);

        DocumentFitJudge::fake(fn (): array => ['verdict' => 'whatever', 'reason' => '', 'unfitting_section_ids' => []]);
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', Tenancy::for($this->account, fn () => Document::query()->sole())));

        $this->assertNull($this->version()->fit);
    }

    public function test_processing_again_judges_anew(): void
    {
        $this->profile();
        $this->judgeSays('misfit', 'Van een ander bedrijf.');
        $document = $this->upload('v1');

        $this->judgeSays('fits', 'Toch van ons.');
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();

        $this->assertSame(KnowledgeFit::Fits, $this->version()->knowledgeFit());
    }

    public function test_a_new_version_is_judged_as_what_it_would_replace(): void
    {
        $document = $this->upload('v1');
        $this->approve($document)->assertSessionHasNoErrors();

        // The same file name in from another company.
        $this->fakePoppler(str_replace('Noordkade', 'Zuidkade', $this->xml));
        $this->actingAs($this->admin)->post(route('knowledge.documents.versions.store', $document), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 v2'),
        ])->assertSessionHasNoErrors();

        DocumentFitJudge::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, '<replaces title="Handboek">')
            && str_contains($prompt->prompt, 'written_by="the knowledge base itself"')
            // Held against the rest, not against itself.
            && ! str_contains($prompt->prompt, '<documents>'));
    }

    public function test_a_rejected_document_still_says_why(): void
    {
        $this->profile();
        $this->judgeSays('misfit', 'Van een ander bedrijf.', all: true);
        $document = $this->upload('v1');

        $this->rejectOnPage($this->admin, $this->runOf($document))->assertSessionHasNoErrors();

        $this->assertSame('Van een ander bedrijf.', $this->version()->fit['reason'] ?? null);
        $this->assertSame(11, $this->version()->fit['unfitting'] ?? null);
    }

    public function test_another_accounts_knowledge_base_is_never_held_against(): void
    {
        $theirs = Account::factory()->create();
        Tenancy::for($theirs, function () {
            KnowledgeProfile::create(['text' => 'De kennisbank van iemand anders.', 'origin' => KnowledgeOrigin::Ai]);
            Document::factory()->withVersion()->create(['title' => 'Hun geheime handboek']);
        });

        // Theirs is no knowledge base to judge ours by.
        $this->upload('v1');
        DocumentFitJudge::assertNeverPrompted();

        $this->profile('Onze kennisbank.');
        $this->upload('v2');

        DocumentFitJudge::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'Onze kennisbank.'));
        DocumentFitJudge::assertNotPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'iemand anders') || str_contains($prompt->prompt, 'geheime'));

        $waiting = Tenancy::for($theirs, fn () => DocumentVersion::factory()->awaitingReview()->create(['fit' => ['verdict' => 'misfit', 'reason' => 'Geheim.', 'sections' => 1, 'unfitting' => 1, 'headings' => []]]));
        $this->actingAs($this->admin)->get(route('knowledge.documents.show', $waiting->document_id))->assertNotFound();
        $this->get(route('knowledge.contributions.show', $this->runOf($waiting)))->assertNotFound();
    }

    private function judgeSays(string $verdict, string $reason, bool $all = false): void
    {
        DocumentFitJudge::fake(fn (): array => [
            'verdict' => $verdict,
            'reason' => $reason,
            'unfitting_section_ids' => $all ? DocumentSection::query()->pluck('id')->all() : [],
        ])->preventStrayPrompts();
    }

    /**
     * Written by a person, so there is something to judge by with nothing approved.
     */
    private function profile(string $text = 'De kennisbank van Noordkade.'): void
    {
        Tenancy::for($this->account, fn () => KnowledgeProfile::create(['text' => $text, 'origin' => KnowledgeOrigin::Manual]));
    }

    private function upload(string $body): Document
    {
        $this->actingAs($this->admin)->post(route('knowledge.documents.store'), [
            'file' => UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 '.$body),
            'type' => 'handbook',
            'is_core' => true,
            'language' => 'nl',
        ])->assertSessionHasNoErrors();

        return Tenancy::for($this->account, fn () => Document::query()->latest('id')->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function approve(Document $document, array $data = []): TestResponse
    {
        return $this->approveOnPage($this->admin, $this->runOf($document), $data);
    }

    private function version(): DocumentVersion
    {
        return Tenancy::for($this->account, fn () => DocumentVersion::query()->latest('id')->firstOrFail());
    }

    private function fakePoppler(string $xml): void
    {
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result($xml),
        ]);
    }
}
