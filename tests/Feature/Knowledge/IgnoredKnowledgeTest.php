<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\User;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * What does not belong here is ignored: kept and shown, counted nowhere. A
 * new version of an ignored document waits like any other, with "leave out"
 * filled in; taking it in brings the document back.
 */
class IgnoredKnowledgeTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_an_ignored_document_is_not_part_of_what_the_knowledge_base_is_about(): void
    {
        [$document] = $this->published('Brochure van een leverancier');
        $this->published('Personeelshandboek');

        $this->actingAs($this->admin)->post(route('knowledge.documents.ignore', $document))->assertSessionHasNoErrors();

        $material = Tenancy::for($this->account, fn () => app(KnowledgeProfileWriter::class)->material(10000));
        $this->assertStringContainsString('Personeelshandboek', $material);
        $this->assertStringNotContainsString('Brochure van een leverancier', $material);

        $this->actingAs($this->admin)->get(route('knowledge.documents.index'))->assertInertia(fn (Assert $page) => $page
            ->where('documents.0.title', 'Brochure van een leverancier')
            ->where('documents.0.ignored', true)
            ->where('documents.1.ignored', false));
    }

    public function test_processing_an_ignored_document_again_keeps_its_passages_out_of_search(): void
    {
        [$document, $version] = $this->published('Brochure');
        $this->actingAs($this->admin)->post(route('knowledge.documents.ignore', $document));

        Tenancy::for($this->account, function () use ($version): void {
            $version->makeCurrent();

            $this->assertSame(0, KnowledgeChunk::query()->where('source_id', $version->id)->where('is_current', true)->count());
        });
    }

    public function test_a_new_version_of_an_ignored_document_is_suggested_to_be_left_out_and_taking_it_in_brings_it_back(): void
    {
        [$document, , $fact] = $this->published('Brochure');
        $this->actingAs($this->admin)->post(route('knowledge.documents.ignore', $document));

        $next = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create(['document_id' => $document->id, 'version_number' => 2]));
        $run = $this->runOf($next);

        $part = $this->checkPage($this->admin, $run)['documents'][0];
        $this->assertSame('omit', $part['suggestion']);
        $this->assertStringContainsString($this->admin->name, (string) $part['reason']);

        $this->chooseOnPage($this->admin, $run, ["d{$next->id}" => 'add'])->assertSessionHasNoErrors();
        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($document, $next, $fact): void {
            $document->refresh();
            $this->assertFalse($document->isIgnored());
            $this->assertSame($next->id, $document->current_version_id);
            // It was not in the new version: it no longer holds, ignored or not.
            $this->assertNotSame(FactStatus::Ignored, $fact->refresh()->status);
        });
    }

    public function test_a_fact_that_does_not_count_cannot_be_ignored_and_one_that_is_not_ignored_cannot_be_put_back(): void
    {
        [, , $fact] = $this->published('Brochure');
        $waiting = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['status' => FactStatus::Proposed]));

        $this->actingAs($this->admin)->post(route('knowledge.facts.ignore', $waiting))->assertConflict();
        $this->actingAs($this->admin)->delete(route('knowledge.facts.restore', $fact))->assertConflict();
    }

    /**
     * @return array{Document, DocumentVersion, KnowledgeFact}
     */
    private function published(string $title): array
    {
        return Tenancy::for($this->account, function () use ($title): array {
            $document = Document::factory()->withVersion()->create(['title' => $title]);
            $version = DocumentVersion::query()->findOrFail($document->current_version_id);
            $section = DocumentSection::factory()->create(['document_id' => $document->id, 'document_version_id' => $version->id]);
            KnowledgeChunk::factory()->create(['section_id' => $section->id]);

            return [$document, $version, KnowledgeFact::factory()->create(['section_id' => $section->id])];
        });
    }
}
