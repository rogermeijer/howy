<?php

namespace Tests\Feature\Knowledge;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Entity;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An administrator switches on keeping track of clients and projects, and says
 * which kinds there are and how they relate.
 */
class EntityAwarenessSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // English for the people, Dutch for the knowledge base.
        $this->account = Account::factory()->create(['locale' => 'en', 'knowledge_locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_switching_on_makes_the_examples_that_were_picked_in_the_knowledge_bases_language(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('account.entity-awareness.update'), ['enabled' => true, 'examples' => ['client', 'project'], 'related' => true])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->account->refresh()->entity_awareness);

        Tenancy::for($this->account, function (): void {
            $this->assertSame(['Klant', 'Project'], EntityType::query()->orderBy('sort_order')->pluck('name')->all());
            $relation = EntityRelationType::query()->sole();
            $this->assertSame('project van', $relation->name);
            $this->assertTrue($relation->shares_knowledge);
            $this->assertSame('Project', $relation->fromType?->name);
            $this->assertSame('Klant', $relation->toType?->name);
        });
    }

    /**
     * @param  array<string, mixed>  $picked
     * @param  list<string>  $types
     */
    #[DataProvider('picks')]
    public function test_only_what_was_picked_is_made(array $picked, array $types): void
    {
        $this->actingAs($this->admin)
            ->patch(route('account.entity-awareness.update'), ['enabled' => true, ...$picked])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->account->refresh()->entity_awareness);

        Tenancy::for($this->account, function () use ($types): void {
            $this->assertSame($types, EntityType::query()->orderBy('sort_order')->pluck('name')->all());
            $this->assertSame(0, EntityRelationType::query()->count());
        });
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function picks(): array
    {
        return [
            'both, unrelated' => [['examples' => ['client', 'project'], 'related' => false], ['Klant', 'Project']],
            'clients only' => [['examples' => ['client'], 'related' => true], ['Klant']],
            'projects only' => [['examples' => ['project'], 'related' => true], ['Project']],
            'none' => [['examples' => []], []],
            'not asked' => [[], []],
        ];
    }

    public function test_an_unknown_example_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('account.entity-awareness.update'), ['enabled' => true, 'examples' => ['supplier']])
            ->assertSessionHasErrors('examples.0');

        $this->assertFalse($this->account->refresh()->entity_awareness);
    }

    public function test_switching_off_keeps_everything_and_switching_on_again_makes_nothing(): void
    {
        $examples = ['enabled' => true, 'examples' => ['client', 'project'], 'related' => true];
        $this->actingAs($this->admin)->patch(route('account.entity-awareness.update'), $examples);

        $entity = Tenancy::for($this->account, function (): Entity {
            $project = EntityType::query()->where('name', 'Project')->sole();
            $project->update(['name' => 'Evenement']);

            return Entity::factory()->create(['entity_type_id' => $project->id]);
        });

        $this->patch(route('account.entity-awareness.update'), ['enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->account->refresh()->entity_awareness);
        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page->where('entityAwareness.enabled', false)->has('entityAwareness.types', 2));
        $this->get(route('knowledge.entities.show', $entity))->assertOk();

        $this->patch(route('account.entity-awareness.update'), $examples);

        Tenancy::for($this->account, fn () => $this->assertSame(['Evenement', 'Klant'], EntityType::query()->orderBy('name')->pluck('name')->all()));
    }

    public function test_an_empty_kind_is_removed_with_the_ways_it_could_relate(): void
    {
        $this->actingAs($this->admin)->patch(route('account.entity-awareness.update'), ['enabled' => true, 'examples' => ['client', 'project'], 'related' => true]);

        [$client, $project] = Tenancy::for($this->account, fn (): array => [
            EntityType::query()->where('name', 'Klant')->sole(),
            EntityType::query()->where('name', 'Project')->sole(),
        ]);

        // A project holds its own kind, not that of clients.
        Tenancy::for($this->account, fn () => Entity::factory()->create(['entity_type_id' => $project->id]));
        $this->delete(route('account.entity-types.destroy', $project))->assertSessionHasErrors('type');
        $this->delete(route('account.entity-types.destroy', $client))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $this->assertSame(['Project'], EntityType::query()->pluck('name')->all());
            $this->assertSame(0, EntityRelationType::query()->count());
        });
    }

    public function test_a_kind_whose_relation_is_in_use_stays(): void
    {
        [$type, $relation] = Tenancy::for($this->account, function (): array {
            [$used, $empty] = [EntityType::factory()->create(), EntityType::factory()->create()];
            $type = EntityRelationType::factory()->create();
            $relation = EntityRelation::create([
                'entity_relation_type_id' => $type->id,
                'from_entity_id' => Entity::factory()->create(['entity_type_id' => $used->id])->id,
                'to_entity_id' => Entity::factory()->create(['entity_type_id' => $used->id])->id,
                'origin' => 'manual',
            ]);
            // Pointed at another kind after it was used.
            $type->update(['to_entity_type_id' => $empty->id]);

            return [$empty, $relation];
        });

        $this->actingAs($this->admin)->delete(route('account.entity-types.destroy', $type))->assertSessionHasErrors('type');

        Tenancy::for($this->account, fn () => $this->assertNotNull($relation->fresh()));
    }

    public function test_types_are_added_changed_and_removed_unless_in_use(): void
    {
        $this->actingAs($this->admin);
        $type = ['name' => 'Leverancier', 'description' => 'Waar we inkopen.', 'identification' => 'Een firma die factureert.', 'is_enabled' => true, 'ai_may_propose' => false];

        $this->post(route('account.entity-types.store'), $type)->assertSessionHasNoErrors();
        $this->post(route('account.entity-types.store'), [...$type, 'name' => ' leverancier '])->assertSessionHasErrors('name');

        $stored = Tenancy::for($this->account, fn () => EntityType::query()->sole());
        $this->assertFalse($stored->ai_may_propose);

        $this->patch(route('account.entity-types.update', $stored), [...$type, 'name' => 'Partner', 'is_enabled' => false])->assertSessionHasNoErrors();
        Tenancy::for($this->account, function () use ($stored): void {
            $this->assertSame('Partner', $stored->refresh()->name);
            $this->assertFalse($stored->is_enabled);
        });

        $entity = Tenancy::for($this->account, fn () => Entity::factory()->create(['entity_type_id' => $stored->id]));
        $this->delete(route('account.entity-types.destroy', $stored))->assertSessionHasErrors('type');

        Tenancy::for($this->account, fn () => $entity->delete());
        $this->delete(route('account.entity-types.destroy', $stored))->assertSessionHasNoErrors();
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityType::query()->count()));
    }

    public function test_relation_types_are_added_changed_and_removed_unless_in_use(): void
    {
        $this->actingAs($this->admin);
        $type = Tenancy::for($this->account, fn () => EntityType::factory()->create());
        $relation = ['name' => 'levert aan', 'inverse_name' => 'krijgt van', 'shares_knowledge' => false, 'from_entity_type_id' => $type->id, 'to_entity_type_id' => null];

        $this->post(route('account.relation-types.store'), $relation)->assertSessionHasNoErrors();
        $this->post(route('account.relation-types.store'), $relation)->assertSessionHasErrors('name');
        $stored = Tenancy::for($this->account, fn () => EntityRelationType::query()->sole());

        $this->patch(route('account.relation-types.update', $stored), [...$relation, 'shares_knowledge' => true])->assertSessionHasNoErrors();
        Tenancy::for($this->account, fn () => $this->assertTrue($stored->refresh()->shares_knowledge));

        $used = Tenancy::for($this->account, fn () => EntityRelation::create([
            'entity_relation_type_id' => $stored->id,
            'from_entity_id' => Entity::factory()->create(['entity_type_id' => $type->id])->id,
            'to_entity_id' => Entity::factory()->create(['entity_type_id' => $type->id])->id,
            'origin' => 'manual',
        ]));
        $this->delete(route('account.relation-types.destroy', $stored))->assertSessionHasErrors('relation');

        Tenancy::for($this->account, fn () => $used->delete());
        $this->delete(route('account.relation-types.destroy', $stored))->assertSessionHasNoErrors();
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityRelationType::query()->count()));
    }

    public function test_members_read_the_settings_and_change_nothing(): void
    {
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();
        [$type, $relation] = Tenancy::for($this->account, fn (): array => [EntityType::factory()->create(), EntityRelationType::factory()->create()]);

        $this->actingAs($member);
        $this->get(route('settings'))->assertOk();
        $this->patch(route('account.entity-awareness.update'), ['enabled' => true])->assertForbidden();
        $this->post(route('account.entity-types.store'))->assertForbidden();
        $this->patch(route('account.entity-types.update', $type))->assertForbidden();
        $this->delete(route('account.entity-types.destroy', $type))->assertForbidden();
        $this->post(route('account.relation-types.store'))->assertForbidden();
        $this->patch(route('account.relation-types.update', $relation))->assertForbidden();
        $this->delete(route('account.relation-types.destroy', $relation))->assertForbidden();

        $this->assertFalse($this->account->refresh()->entity_awareness);
    }
}
