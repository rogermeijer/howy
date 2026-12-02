<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\RefreshEntitySummaries;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Entity;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\KnowledgeFact;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\EntitySummarizer;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntitySummaryWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use RuntimeException;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * Each client or project has an overview, written from what is approved about
 * it and rewritten when that changes.
 */
class EntitySummaryTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->fakeKnowledgeAi();
        $this->account = Account::factory()->create(['locale' => 'nl']);
    }

    public function test_it_is_written_from_what_is_known_of_it_newest_first(): void
    {
        $entity = Tenancy::for($this->account, function (): Entity {
            $entity = Entity::factory()->create(['name' => 'Mysteryland', 'description' => 'Festival']);
            $client = Entity::factory()->create(['name' => 'Halte Live']);
            EntityRelation::create(['entity_relation_type_id' => EntityRelationType::factory()->create(['name' => 'project van'])->id, 'from_entity_id' => $entity->id, 'to_entity_id' => $client->id, 'origin' => 'manual']);

            $links = app(EntityLinks::class);
            $links->link($entity, KnowledgeFact::factory()->create(['statement' => 'De opbouw is op 17 augustus.', 'valid_from' => '2026-01-01']));
            $links->link($entity, KnowledgeFact::factory()->create(['statement' => 'De opbouw is op 18 augustus.', 'valid_from' => '2026-05-01']));
            $links->link($entity, KnowledgeFact::factory()->create(['statement' => 'Was zo.', 'status' => FactStatus::Expired]));
            $links->link($entity, KnowledgeFact::factory()->create(['statement' => 'Wacht nog.', 'status' => FactStatus::Proposed]));
            $document = Document::factory()->withVersion()->create(['title' => 'Draaiboek ML']);
            $links->link($entity, DocumentVersion::query()->findOrFail($document->current_version_id));

            app(EntitySummaryWriter::class)->refreshStale();

            return $entity->refresh();
        });

        $this->assertSame('Overzicht.', $entity->summary);
        $this->assertFalse($entity->summary_stale);

        EntitySummarizer::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "Mysteryland\n\n<description>\nFestival")
            && str_contains($prompt->prompt, '- project van Halte Live')
            && strpos($prompt->prompt, '18 augustus') < strpos($prompt->prompt, '17 augustus')
            && str_contains($prompt->prompt, '- Draaiboek ML:')
            && ! str_contains($prompt->prompt, 'Was zo.')
            && ! str_contains($prompt->prompt, 'Wacht nog.'));

        $this->actingAs(User::factory()->withAccount($this->account)->create())
            ->get(route('knowledge.entities.show', $entity))
            ->assertInertia(fn (Assert $page) => $page->where('entity.summary', 'Overzicht.'));
    }

    public function test_without_anything_known_there_is_no_call_and_no_overview(): void
    {
        Tenancy::for($this->account, function (): void {
            $entity = Entity::factory()->create(['summary' => 'Oud.', 'summary_stale' => true]);

            app(EntitySummaryWriter::class)->refreshStale();

            $this->assertNull($entity->refresh()->summary);
        });

        EntitySummarizer::assertNeverPrompted();
    }

    public function test_one_that_fails_stays_stale_and_the_others_get_theirs(): void
    {
        EntitySummarizer::fake(fn (string $prompt): array => str_contains($prompt, 'Eerste') ? throw new RuntimeException('HTTP request returned status code 500') : ['summary' => 'Goed.']);

        Tenancy::for($this->account, function (): void {
            $entities = [Entity::factory()->create(['name' => 'Eerste']), Entity::factory()->create(['name' => 'Tweede'])];

            foreach ($entities as $entity) {
                app(EntityLinks::class)->link($entity, KnowledgeFact::factory()->create());
            }

            $this->assertSame(1, app(EntitySummaryWriter::class)->refreshStale());
            $this->assertTrue($entities[0]->refresh()->summary_stale);
            $this->assertSame('Goed.', $entities[1]->refresh()->summary);
        });
    }

    public function test_what_changes_about_it_has_it_rewritten(): void
    {
        $admin = User::factory()->withAccount($this->account)->create();
        [$entity, $fact] = Tenancy::for($this->account, fn (): array => [Entity::factory()->create(), KnowledgeFact::factory()->create()]);

        $this->actingAs($admin)->post(route('knowledge.entity-links.fact', $fact), ['entity_id' => $entity->id]);
        Tenancy::for($this->account, fn () => $this->assertTrue($entity->refresh()->summary_stale));
        Queue::assertPushed(RefreshEntitySummaries::class);

        $other = Tenancy::for($this->account, function () use ($entity): Entity {
            $entity->update(['summary_stale' => false]);

            return Entity::factory()->create(['entity_type_id' => $entity->entity_type_id]);
        });

        Tenancy::for($this->account, fn () => app(EntityCatalog::class)->merge($other, $entity));
        Tenancy::for($this->account, fn () => $this->assertTrue($entity->refresh()->summary_stale));
    }
}
