<?php

namespace Tests\Feature\Knowledge;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Another account's clients and projects cannot be seen, changed, linked or
 * linked to.
 */
class EntityIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Account $ours;

    private Account $theirs;

    private User $admin;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ours = Account::factory()->create();
        $this->theirs = Account::factory()->create();
        $this->admin = User::factory()->withAccount($this->ours)->create();
        $this->entity = Tenancy::for($this->theirs, fn () => Entity::factory()->create(['name' => 'Halte Live B.V.']));

        $this->actingAs($this->admin);
    }

    public function test_every_route_of_another_accounts_entity_404s(): void
    {
        [$type, $relationType, $identifier, $relation] = Tenancy::for($this->theirs, function (): array {
            $relationType = EntityRelationType::factory()->create();
            $other = Entity::factory()->create(['entity_type_id' => $this->entity->entity_type_id]);

            return [
                EntityType::query()->sole(),
                $relationType,
                EntityIdentifier::query()->where('entity_id', $this->entity->id)->sole(),
                EntityRelation::create(['entity_relation_type_id' => $relationType->id, 'from_entity_id' => $this->entity->id, 'to_entity_id' => $other->id, 'origin' => 'manual']),
            ];
        });

        $this->get(route('knowledge.entities.show', $this->entity))->assertNotFound();
        $this->patch(route('knowledge.entities.update', $this->entity), ['name' => 'Anders'])->assertNotFound();
        $this->post(route('knowledge.entities.archive', $this->entity))->assertNotFound();
        $this->post(route('knowledge.entities.restore', $this->entity))->assertNotFound();
        $this->post(route('knowledge.entities.merge', $this->entity), ['target_id' => $this->entity->id])->assertNotFound();
        $this->post(route('knowledge.entities.identifiers.store', $this->entity), ['kind' => 'alias', 'value' => 'HL'])->assertNotFound();
        $this->delete(route('knowledge.entities.identifiers.destroy', [$this->entity, $identifier]))->assertNotFound();
        $this->post(route('knowledge.entities.relations.store', $this->entity))->assertNotFound();
        $this->delete(route('knowledge.entities.relations.destroy', [$this->entity, $relation]))->assertNotFound();
        $this->patch(route('account.entity-types.update', $type), ['name' => 'Anders', 'is_enabled' => true, 'ai_may_propose' => true])->assertNotFound();
        $this->delete(route('account.entity-types.destroy', $type))->assertNotFound();
        $this->patch(route('account.relation-types.update', $relationType), ['name' => 'Anders', 'shares_knowledge' => true])->assertNotFound();
        $this->delete(route('account.relation-types.destroy', $relationType))->assertNotFound();

        // Their relation, reached through an entity of ours.
        $mine = Tenancy::for($this->ours, fn () => Entity::factory()->create());
        $this->delete(route('knowledge.entities.relations.destroy', [$mine, $relation]))->assertNotFound();
        $this->delete(route('knowledge.entities.identifiers.destroy', [$mine, $identifier]))->assertNotFound();

        Tenancy::for($this->theirs, function () use ($relation): void {
            $this->assertSame('Halte Live B.V.', $this->entity->refresh()->name);
            $this->assertNotNull($relation->fresh());
        });
    }

    public function test_lists_and_the_picker_hold_nothing_of_another_account(): void
    {
        Tenancy::for($this->ours, fn () => EntityType::factory()->create(['name' => 'Klant']));

        $this->get(route('knowledge.entities.index', ['type' => $this->entity->entity_type_id]))
            ->assertInertia(fn (Assert $page) => $page->has('types', 1)->where('types.0.name', 'Klant')->has('entities.data', 0));
        $this->getJson(route('knowledge.entities.lookup', ['q' => 'halte']))->assertOk()->assertExactJson([]);
        $this->getJson(route('knowledge.entities.lookup', ['type' => $this->entity->entity_type_id]))->assertExactJson([]);
        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page->has('entityAwareness.types', 1));
    }

    public function test_nothing_of_another_account_is_linked_or_linked_to(): void
    {
        [$fact, $document, $email, $topic] = Tenancy::for($this->theirs, fn (): array => $this->targets());
        [$ourFact, $ourDocument, $ourEmail, $ourTopic] = Tenancy::for($this->ours, fn (): array => $this->targets());
        $mine = Tenancy::for($this->ours, fn () => Entity::factory()->create());

        // Theirs cannot be linked to ours.
        $this->post(route('knowledge.entity-links.fact', $fact), ['entity_id' => $mine->id])->assertNotFound();
        $this->post(route('knowledge.entity-links.document', [$document->id, $document->current_version_id]), ['entity_id' => $mine->id])->assertNotFound();
        $this->post(route('knowledge.entity-links.document', [$ourDocument->id, $document->current_version_id]), ['entity_id' => $mine->id])->assertNotFound();
        $this->post(route('knowledge.entity-links.email', $email), ['entity_id' => $mine->id])->assertNotFound();
        $this->post(route('knowledge.entity-links.topic', $topic), ['entity_id' => $mine->id])->assertNotFound();

        // Ours cannot be linked to theirs.
        foreach ([
            route('knowledge.entity-links.fact', $ourFact),
            route('knowledge.entity-links.document', [$ourDocument->id, $ourDocument->current_version_id]),
            route('knowledge.entity-links.email', $ourEmail),
            route('knowledge.entity-links.topic', $ourTopic),
        ] as $url) {
            $this->post($url, ['entity_id' => $this->entity->id])->assertSessionHasErrors('entity_id');
        }

        Tenancy::for($this->ours, fn () => $this->assertSame(0, EntityLink::query()->count()));

        // Their link stays.
        $link = Tenancy::for($this->theirs, fn () => app(EntityLinks::class)->link($this->entity, $fact));
        $this->delete(route('knowledge.entity-links.destroy', $link))->assertNotFound();
        Tenancy::for($this->theirs, fn () => $this->assertNotNull($link->fresh()));
    }

    public function test_another_accounts_ids_in_a_form_are_refused(): void
    {
        $mine = Tenancy::for($this->ours, fn () => Entity::factory()->create());
        [$relationType, $theirRelationType] = [
            Tenancy::for($this->ours, fn () => EntityRelationType::factory()->create()),
            Tenancy::for($this->theirs, fn () => EntityRelationType::factory()->create()),
        ];

        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $this->entity->entity_type_id, 'name' => 'Nieuw'])->assertSessionHasErrors('entity_type_id');
        $this->post(route('knowledge.entities.merge', $mine), ['target_id' => $this->entity->id])->assertNotFound();
        $this->post(route('knowledge.entities.relations.store', $mine), ['entity_relation_type_id' => $relationType->id, 'entity_id' => $this->entity->id, 'inverse' => false])->assertSessionHasErrors('entity_id');
        $other = Tenancy::for($this->ours, fn () => Entity::factory()->create());
        $this->post(route('knowledge.entities.relations.store', $mine), ['entity_relation_type_id' => $theirRelationType->id, 'entity_id' => $other->id, 'inverse' => false])->assertNotFound();
        $this->post(route('account.relation-types.store'), ['name' => 'hoort bij', 'shares_knowledge' => true, 'from_entity_type_id' => $this->entity->entity_type_id])->assertSessionHasErrors('from_entity_type_id');
    }

    public function test_the_same_name_in_another_account_is_free(): void
    {
        $type = Tenancy::for($this->ours, fn () => EntityType::factory()->create());

        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $type->id, 'name' => 'Halte Live B.V.'])->assertSessionHasNoErrors();
    }

    public function test_members_read_and_change_nothing(): void
    {
        $member = User::factory()->withAccount($this->ours, isAdmin: false)->create();
        [$mine, $fact] = Tenancy::for($this->ours, fn (): array => [Entity::factory()->create(), KnowledgeFact::factory()->create()]);
        $link = Tenancy::for($this->ours, fn () => app(EntityLinks::class)->link($mine, $fact));

        $this->actingAs($member);
        $this->get(route('knowledge.entities.index'))->assertOk();
        $this->get(route('knowledge.entities.show', $mine))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(route('knowledge.entities.store'))->assertForbidden();
        $this->patch(route('knowledge.entities.update', $mine))->assertForbidden();
        $this->post(route('knowledge.entities.archive', $mine))->assertForbidden();
        $this->post(route('knowledge.entities.merge', $mine))->assertForbidden();
        $this->post(route('knowledge.entities.identifiers.store', $mine))->assertForbidden();
        $this->post(route('knowledge.entities.relations.store', $mine))->assertForbidden();
        $this->post(route('knowledge.entity-links.fact', $fact))->assertForbidden();
        $this->delete(route('knowledge.entity-links.destroy', $link))->assertForbidden();
    }

    /**
     * @return array{KnowledgeFact, Document, Email, KnowledgeTopic}
     */
    private function targets(): array
    {
        return [
            KnowledgeFact::factory()->create(),
            Document::factory()->withVersion()->create(),
            Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]),
            KnowledgeTopic::factory()->create(),
        ];
    }
}
