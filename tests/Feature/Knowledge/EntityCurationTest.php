<?php

namespace Tests\Feature\Knowledge;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use App\Enums\FactStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityExternalRef;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntityNames;
use App\Services\Knowledge\Review\DocumentReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Administrators keep clients, projects and other kinds of things, and say
 * what knowledge is about.
 */
class EntityCurationTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private User $admin;

    private EntityType $client;

    private EntityType $project;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('knowledge');

        $this->account = Account::factory()->create(['domain' => 'licht.nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();

        [$this->client, $this->project] = Tenancy::for($this->account, fn (): array => [
            EntityType::factory()->create(['name' => 'Klant', 'sort_order' => 1]),
            EntityType::factory()->create(['name' => 'Project', 'sort_order' => 2]),
        ]);

        $this->actingAs($this->admin);
    }

    public function test_names_are_compared_without_accents_punctuation_or_legal_form(): void
    {
        $this->assertSame('halte live', EntityNames::normalize('  Halte-Live B.V. '));
        $this->assertSame('cafe de brug', EntityNames::normalize('Café De Brug'));
        $this->assertSame('bv', EntityNames::normalize('BV'));
        $this->assertSame('株式会社', EntityNames::normalize('株式会社'));
        $this->assertSame('acme.nl', EntityNames::identifier(EntityIdentifierKind::EmailDomain, ' @Acme.nl'));
        $this->assertSame('PO2024-17', EntityNames::identifier(EntityIdentifierKind::Code, 'po 2024-17'));
    }

    public function test_one_is_added_with_its_other_names_and_found_by_them(): void
    {
        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $this->project->id, 'name' => 'Mysteryland', 'description' => 'Festival', 'aliases' => ['ML', 'Mystery Land']])
            ->assertSessionHasNoErrors();

        $entity = $this->entity('Mysteryland');
        $this->assertSame(EntityOrigin::Manual, $entity->origin);
        $this->assertSame(['alias:ml', 'alias:mystery land', 'name:mysteryland'], $this->identifiers($entity));

        $this->getJson(route('knowledge.entities.lookup', ['q' => 'ml']))->assertJsonPath('0.name', 'Mysteryland')->assertJsonPath('0.aliases', ['ML', 'Mystery Land']);
        $this->getJson(route('knowledge.entities.lookup', ['q' => 'ml', 'type' => $this->client->id]))->assertExactJson([]);

        // Once per kind; a project may be called after a client.
        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $this->project->id, 'name' => 'mysteryland bv'])->assertSessionHasErrors('name');
        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $this->client->id, 'name' => 'Mysteryland'])->assertSessionHasNoErrors();
        $this->post(route('knowledge.entities.store'), ['entity_type_id' => $this->client->id, 'name' => 'Halte', 'aliases' => ['x']])->assertSessionHasErrors('aliases.0');
    }

    public function test_a_rename_is_what_it_is_recognised_by(): void
    {
        $entity = Tenancy::for($this->account, fn () => app(EntityCatalog::class)->create($this->client, 'Halte', aliases: ['Halte Live']));

        $this->patch(route('knowledge.entities.update', $entity), ['name' => 'Halte Live B.V.', 'description' => 'Theater'])->assertSessionHasNoErrors();

        $this->assertSame('Theater', $entity->refresh()->description);
        $this->assertSame(['name:halte live'], $this->identifiers($entity));

        // Its own name is no clash.
        $this->patch(route('knowledge.entities.update', $entity), ['name' => 'Halte Live'])->assertSessionHasNoErrors();
    }

    public function test_what_says_nothing_about_who_it_is_is_refused(): void
    {
        $entity = Tenancy::for($this->account, function (): Entity {
            Mailbox::factory()->create(['email_address' => 'info@licht-events.nl']);

            return Entity::factory()->create(['entity_type_id' => $this->client->id]);
        });
        $add = fn (string $kind, string $value) => $this->post(route('knowledge.entities.identifiers.store', $entity), ['kind' => $kind, 'value' => $value]);

        foreach ([
            ['email_domain', 'gmail.com'], ['email_domain', 'licht.nl'], ['email_domain', 'licht-events.nl'], ['email_domain', 'geen domein'],
            ['email_address', 'jan@licht.nl'], ['email_address', 'info@licht-events.nl'], ['email_address', 'jan'],
            ['alias', 'x'], ['alias', 'jan@acme.nl'], ['name', 'Anders'],
        ] as [$kind, $value]) {
            $add($kind, $value)->assertSessionHasErrors();
        }

        $add('email_domain', '@Acme.nl')->assertSessionHasNoErrors();
        $add('email_domain', 'acme.nl')->assertSessionHasNoErrors();
        $add('email_address', 'Jan.Acme@gmail.com')->assertSessionHasNoErrors();
        $add('code', 'KL 104')->assertSessionHasNoErrors();

        $this->assertSame(['code:KL104', 'email_address:jan.acme@gmail.com', 'email_domain:acme.nl'], array_slice($this->identifiers($entity), 0, 3));

        $domain = Tenancy::for($this->account, fn () => EntityIdentifier::query()->where('kind', 'email_domain')->sole());
        $name = Tenancy::for($this->account, fn () => EntityIdentifier::query()->where('kind', 'name')->where('entity_id', $entity->id)->sole());
        $this->delete(route('knowledge.entities.identifiers.destroy', [$entity, $domain]))->assertSessionHasNoErrors();
        $this->delete(route('knowledge.entities.identifiers.destroy', [$entity, $name]))->assertConflict();
        $this->assertCount(3, $this->identifiers($entity));
    }

    public function test_an_archived_one_stays_found_but_is_not_listed(): void
    {
        $entity = Tenancy::for($this->account, fn () => Entity::factory()->create(['entity_type_id' => $this->client->id, 'name' => 'Oude klant']));

        $this->post(route('knowledge.entities.archive', $entity));
        $this->assertSame(EntityStatus::Archived, $entity->refresh()->status);
        $this->get(route('knowledge.entities.index', ['type' => $this->client->id]))->assertInertia(fn (Assert $page) => $page->has('entities.data', 0));
        $this->get(route('knowledge.entities.index', ['type' => $this->client->id, 'archived' => 1]))->assertInertia(fn (Assert $page) => $page->has('entities.data', 1));
        $this->getJson(route('knowledge.entities.lookup'))->assertExactJson([]);
        $this->getJson(route('knowledge.entities.lookup', ['q' => 'oude']))->assertJsonPath('0.archived', true);

        $this->post(route('knowledge.entities.restore', $entity));
        $this->assertSame(EntityStatus::Active, $entity->refresh()->status);
    }

    public function test_merging_loses_nothing_and_doubles_nothing(): void
    {
        [$source, $target, $both, $one] = Tenancy::for($this->account, function (): array {
            $catalog = app(EntityCatalog::class);
            $links = app(EntityLinks::class);
            $source = $catalog->create($this->client, 'Haltelive', aliases: ['HL']);
            $target = $catalog->create($this->client, 'Halte Live B.V.', aliases: ['HL']);
            $project = $catalog->create($this->project, 'Zomer');
            [$both, $one] = [KnowledgeFact::factory()->create(), KnowledgeFact::factory()->create()];

            foreach ([$source, $target] as $entity) {
                $links->link($entity, $both);
            }
            $links->link($source, $one);

            $type = EntityRelationType::factory()->create();
            foreach ([[$project, $source], [$project, $target], [$source, $target]] as [$from, $to]) {
                EntityRelation::create(['entity_relation_type_id' => $type->id, 'from_entity_id' => $from->id, 'to_entity_id' => $to->id, 'origin' => 'manual']);
            }
            EntityExternalRef::create(['entity_id' => $source->id, 'provider' => 'crm', 'external_id' => '42']);

            return [$source, $target, $both, $one];
        });

        // Of one kind only, and not into itself.
        $project = $this->entity('Zomer');
        $this->post(route('knowledge.entities.merge', $source), ['target_id' => $project->id])->assertSessionHasErrors('target_id');
        $this->post(route('knowledge.entities.merge', $source), ['target_id' => $source->id])->assertSessionHasErrors('target_id');

        $this->post(route('knowledge.entities.merge', $source), ['target_id' => $target->id])->assertRedirect(route('knowledge.entities.show', $target));

        Tenancy::for($this->account, function () use ($source, $target, $both, $one): void {
            $this->assertNull($source->fresh());
            $this->assertSame([$both->id, $one->id], EntityLink::query()->where('entity_id', $target->id)->orderBy('knowledge_fact_id')->pluck('knowledge_fact_id')->all());
            $this->assertSame(['alias:haltelive', 'alias:hl', 'name:halte live'], $this->identifiers($target));
            $this->assertSame(1, EntityRelation::query()->count());
            $this->assertSame($target->id, EntityExternalRef::query()->sole()->entity_id);
            $this->assertTrue($target->refresh()->summary_stale);
        });
    }

    public function test_relations_are_made_from_either_side_and_only_where_they_fit(): void
    {
        [$client, $project, $type] = Tenancy::for($this->account, fn (): array => [
            Entity::factory()->create(['entity_type_id' => $this->client->id, 'name' => 'Halte']),
            Entity::factory()->create(['entity_type_id' => $this->project->id, 'name' => 'Zomer']),
            EntityRelationType::factory()->create(['name' => 'project van', 'inverse_name' => 'heeft project', 'from_entity_type_id' => $this->project->id, 'to_entity_type_id' => $this->client->id]),
        ]);

        $this->post(route('knowledge.entities.relations.store', $client), ['entity_relation_type_id' => $type->id, 'entity_id' => $project->id, 'inverse' => false])->assertSessionHasErrors('entity_id');
        $this->post(route('knowledge.entities.relations.store', $client), ['entity_relation_type_id' => $type->id, 'entity_id' => $client->id, 'inverse' => true])->assertSessionHasErrors('entity_id');
        $this->post(route('knowledge.entities.relations.store', $client), ['entity_relation_type_id' => $type->id, 'entity_id' => $project->id, 'inverse' => true])->assertSessionHasNoErrors();
        $this->post(route('knowledge.entities.relations.store', $project), ['entity_relation_type_id' => $type->id, 'entity_id' => $client->id, 'inverse' => false])->assertSessionHasNoErrors();

        $relation = Tenancy::for($this->account, fn () => EntityRelation::query()->sole());
        $this->get(route('knowledge.entities.show', $client))->assertInertia(fn (Assert $page) => $page->where('relations.0.label', 'heeft project')->where('relations.0.entity.name', 'Zomer'));
        $this->get(route('knowledge.entities.show', $project))->assertInertia(fn (Assert $page) => $page->where('relations.0.label', 'project van'));

        $bystander = Tenancy::for($this->account, fn () => Entity::factory()->create(['entity_type_id' => $this->client->id]));
        $this->delete(route('knowledge.entities.relations.destroy', [$bystander, $relation]))->assertNotFound();
        $this->delete(route('knowledge.entities.relations.destroy', [$client, $relation]))->assertSessionHasNoErrors();
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityRelation::query()->count()));
    }

    public function test_facts_documents_threads_and_folders_are_linked_and_shown(): void
    {
        [$entity, $fact, $expired, $document, $email, $topic] = Tenancy::for($this->account, fn (): array => [
            Entity::factory()->create(['entity_type_id' => $this->client->id, 'name' => 'Halte']),
            KnowledgeFact::factory()->create(['statement' => 'Halte betaalt in 60 dagen.']),
            KnowledgeFact::factory()->create(['status' => FactStatus::Expired]),
            Document::factory()->withVersion()->create(['title' => 'Contract Halte']),
            Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'subject' => 'Over Halte']),
            KnowledgeTopic::factory()->create(['name' => 'Producties']),
        ]);

        foreach ([
            route('knowledge.entity-links.fact', $fact),
            route('knowledge.entity-links.fact', $fact),
            route('knowledge.entity-links.fact', $expired),
            route('knowledge.entity-links.document', [$document, $document->current_version_id]),
            route('knowledge.entity-links.email', $email),
            route('knowledge.entity-links.topic', $topic),
        ] as $url) {
            $this->post($url, ['entity_id' => $entity->id])->assertSessionHasNoErrors();
        }

        Tenancy::for($this->account, function () use ($entity): void {
            $this->assertSame(5, $entity->links()->count());
            $this->assertSame($this->admin->id, EntityLink::query()->firstOrFail()->created_by_user_id);
            $this->assertTrue($entity->refresh()->summary_stale);
        });

        $this->get(route('knowledge.entities.show', $entity))->assertInertia(fn (Assert $page) => $page
            ->has('facts.data', 1)
            ->where('facts.data.0.statement', 'Halte betaalt in 60 dagen.')
            ->where('documents.0.title', 'Contract Halte')
            ->where('threads.0.subject', 'Over Halte')
            ->where('folders.0.name', 'Producties'));
        $this->get(route('knowledge.entities.index', ['type' => $this->client->id]))->assertInertia(fn (Assert $page) => $page->where('entities.data.0.factsCount', 1)->where('entities.data.0.documentsCount', 1));
        $this->get(route('knowledge.documents.show', $document))->assertInertia(fn (Assert $page) => $page->where('entities.0.name', 'Halte')->where('entities.0.type', 'Klant'));
        $this->get(route('knowledge.topics.show', $topic))->assertInertia(fn (Assert $page) => $page->where('entities.0.name', 'Halte'));
        $this->get(route('emails.show', $email))->assertInertia(fn (Assert $page) => $page->where('entities.0.name', 'Halte'));

        // Only of what is linked to it.
        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('knowledge_topic_id', $topic->id)->sole());
        $this->delete(route('knowledge.entity-links.destroy', $link));
        $this->get(route('knowledge.topics.show', $topic))->assertInertia(fn (Assert $page) => $page->has('entities', 0));
    }

    public function test_a_thread_is_one_thing(): void
    {
        [$entity, $first, $second, $elsewhere] = Tenancy::for($this->account, function (): array {
            $mailbox = Mailbox::factory()->create();
            $thread = ['mailbox_id' => $mailbox->id, 'provider_thread_id' => 'draad'];

            return [
                Entity::factory()->create(['entity_type_id' => $this->client->id]),
                Email::factory()->create($thread),
                Email::factory()->create($thread),
                Email::factory()->create(['mailbox_id' => $mailbox->id]),
            ];
        });

        foreach ([$first, $second, $elsewhere] as $email) {
            $this->post(route('knowledge.entity-links.email', $email), ['entity_id' => $entity->id]);
        }

        $this->get(route('emails.show', $first))->assertInertia(fn (Assert $page) => $page->has('entities', 1));
        $this->get(route('knowledge.entities.show', $entity))->assertInertia(fn (Assert $page) => $page->has('threads', 2));

        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('email_id', $second->id)->sole());
        $this->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company'])->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame([$elsewhere->id], EntityLink::query()->pluck('email_id')->all()));
    }

    public function test_a_new_version_takes_over_what_people_said_the_one_before_was_about(): void
    {
        [$entity, $guessed, $document, $version] = Tenancy::for($this->account, function (): array {
            $document = Document::factory()->withVersion()->create();
            [$entity, $guessed] = [Entity::factory()->create(['name' => 'Halte']), Entity::factory()->create()];
            $current = DocumentVersion::query()->findOrFail($document->current_version_id);
            app(EntityLinks::class)->link($entity, $current);
            app(EntityLinks::class)->link($guessed, $current, EntityOrigin::Ai);

            $version = DocumentVersion::factory()->awaitingReview()->create(['document_id' => $document->id, 'version_number' => 2]);
            app(DocumentReview::class)->approve($version, $this->admin);

            return [$entity, $guessed, $document, $version];
        });

        Tenancy::for($this->account, function () use ($entity, $version): void {
            $this->assertSame([$entity->id], $version->entityLinks()->pluck('entity_id')->all());
        });

        // Its page goes by the version that is published, so it is one document and can be taken away.
        $this->get(route('knowledge.entities.show', $entity))->assertInertia(fn (Assert $page) => $page->has('documents', 1)->where('documents.0.id', $document->id));
        $this->get(route('knowledge.entities.show', $guessed))->assertInertia(fn (Assert $page) => $page->has('documents', 0));

        $link = Tenancy::for($this->account, fn () => $version->entityLinks()->sole());
        $this->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company'])->assertSessionHasNoErrors();
        $this->get(route('knowledge.entities.show', $entity))->assertInertia(fn (Assert $page) => $page->has('documents', 0));
    }

    public function test_the_knowledge_page_shows_the_kinds_while_it_is_on_and_as_long_as_there_are_any(): void
    {
        Tenancy::for($this->account, fn () => Entity::factory()->create(['entity_type_id' => $this->client->id, 'name' => 'Halte']));

        $this->get(route('knowledge'))->assertInertia(fn (Assert $page) => $page->has('entityTypes', 1)->where('entityTypes.0.name', 'Klant'));

        $this->account->forceFill(['entity_awareness' => true])->save();

        $this->get(route('knowledge'))->assertInertia(fn (Assert $page) => $page
            ->has('entityTypes', 2)
            ->where('entityTypes.0.count', 1)
            ->where('entityTypes.0.recent.0.name', 'Halte')
            ->where('entityTypes.1.count', 0));
    }

    private function entity(string $name): Entity
    {
        return Tenancy::for($this->account, fn () => Entity::query()->where('name', $name)->sole());
    }

    /**
     * @return list<string>
     */
    private function identifiers(Entity $entity): array
    {
        return Tenancy::for($this->account, fn () => array_values(EntityIdentifier::query()
            ->where('entity_id', $entity->id)
            ->get()
            ->map(fn (EntityIdentifier $identifier): string => $identifier->kind->value.':'.$identifier->normalized_value)
            ->sort()
            ->all()));
    }
}
