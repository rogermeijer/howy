<?php

namespace Tests\Feature\Knowledge;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityMentionTarget;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\EntityMatchJudge;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\SearchQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * Howy goes through what is known already for what is about a client, links
 * what it is sure of, asks about the rest and can take it back.
 */
class ExistingKnowledgeTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private Account $account;

    private User $admin;

    private EntityType $client;

    private Entity $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeKnowledgeAi();
        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->account->forceFill(['entity_awareness' => true])->save();
        $this->admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function (): void {
            $this->client = EntityType::factory()->create(['name' => 'Klant']);
            $catalog = app(EntityCatalog::class);
            $this->acme = $catalog->create($this->client, 'Acme B.V.', aliases: ['Acme']);
            $catalog->identify($this->acme, EntityIdentifierKind::EmailDomain, 'acme.nl');
        });

        $this->actingAs($this->admin);
    }

    public function test_what_it_is_sure_of_is_linked_and_the_rest_is_asked(): void
    {
        [$sure, $unsure, $off, $other, $version, $email] = Tenancy::for($this->account, function (): array {
            $document = Document::factory()->withVersion()->create(['title' => 'Contract Acme']);
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'cc' => [['name' => null, 'email' => 'jan@acme.nl']]]);
            $this->mailRead($email);
            // Not read by Howy: no knowledge.
            Email::factory()->create(['mailbox_id' => $email->mailbox_id, 'from_email' => 'jan@acme.nl']);

            return [
                KnowledgeFact::factory()->create(['statement' => 'Acme betaalt binnen 60 dagen.']),
                KnowledgeFact::factory()->create(['statement' => 'De acme van het jaar is juli.']),
                KnowledgeFact::factory()->create(['statement' => 'Acme is ook een stripmerk.']),
                KnowledgeFact::factory()->create(['statement' => 'Klanten betalen binnen 30 dagen.']),
                DocumentVersion::query()->findOrFail($document->current_version_id),
                $email,
            ];
        });
        $this->judges(['60 dagen' => 0.95, 'Contract Acme' => 0.9, 'van het jaar' => 0.5, 'stripmerk' => 0.1]);

        $this->post(route('knowledge.link-runs.entity', $this->acme))->assertSessionHasNoErrors();

        $run = Tenancy::for($this->account, function () use ($sure, $unsure, $off, $other, $version, $email): Run {
            $run = Run::query()->where('kind', RunKind::Link)->sole();
            $this->assertSame([RunStatus::ActionRequired, RunOutcome::Linked], [$run->status, $run->outcome]);

            $this->assertSame([$sure->id], $this->acme->links()->whereNotNull('knowledge_fact_id')->pluck('knowledge_fact_id')->all());
            $this->assertSame([$version->id], $this->acme->links()->whereNotNull('document_version_id')->pluck('document_version_id')->all());
            $this->assertSame([$email->id], $this->acme->links()->whereNotNull('email_id')->pluck('email_id')->all());
            $this->assertSame(EntityOrigin::Identifier, $this->acme->links()->whereNotNull('email_id')->sole()->origin);
            $this->assertSame(3, EntityLink::query()->where('run_id', $run->id)->count());

            // Only the one it is not sure of is asked, and it stays as it was.
            $this->assertSame([$unsure->id], EntityMentionTarget::query()->pluck('knowledge_fact_id')->all());
            $found = array_column(app(KnowledgeSearch::class)->search(new SearchQuery('acme jaar juli stripmerk betalen', entityIds: []))->facts, 'id');
            $this->assertContains($unsure->id, $found);
            $this->assertContains($off->id, $found);
            $this->assertContains($other->id, $found);

            return $run;
        });

        EntityMatchJudge::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'acme.nl') && ! str_contains($prompt->prompt, '30 dagen'));

        $page = $this->checkPage($this->admin, $run);
        $this->assertTrue($page['find']);
        $this->assertSame(['De acme van het jaar is juli.'], $page['questions'][0]['samples']);

        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($run, $unsure): void {
            $this->assertSame(1, $unsure->entityLinks()->where('run_id', $run->id)->count());
            $this->assertSame(RunStatus::Done, $run->refresh()->status);
        });
    }

    public function test_kept_out_what_was_asked_stays_as_it_was(): void
    {
        $fact = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['statement' => 'De acme van het jaar.']));
        $this->judges(['van het jaar' => 0.5]);
        $this->post(route('knowledge.link-runs.entity', $this->acme));
        $run = Tenancy::for($this->account, fn () => Run::query()->where('kind', RunKind::Link)->sole());

        $this->rejectOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact, $run): void {
            $this->assertSame(0, $fact->entityLinks()->count());
            $this->assertSame(0, EntityMentionTarget::query()->count());
            $this->assertNull($run->refresh()->waitingStep(RunStepType::ConfirmEntities));
        });
    }

    public function test_what_it_linked_can_be_taken_back_and_what_people_linked_stays(): void
    {
        [$found, $byHand] = Tenancy::for($this->account, function (): array {
            $facts = [KnowledgeFact::factory()->create(['statement' => 'Acme betaalt binnen 60 dagen.']), KnowledgeFact::factory()->create(['statement' => 'Iets anders.'])];
            app(EntityLinks::class)->link($this->acme, $facts[1], EntityOrigin::Manual, $this->admin);

            return $facts;
        });
        $this->judges(['60 dagen' => 0.9]);
        $this->post(route('knowledge.link-runs.entity', $this->acme));
        $run = Tenancy::for($this->account, fn () => Run::query()->where('kind', RunKind::Link)->sole());
        $this->get(route('knowledge.entities.show', $this->acme))->assertInertia(fn (Assert $page) => $page->where('find.linked', 1)->where('find.active', false));
        $this->get(route('inbox.runs.show', $run))->assertOk();

        $this->delete(route('knowledge.link-runs.destroy', $run))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($found, $byHand): void {
            $this->assertSame(0, $found->entityLinks()->count());
            $this->assertSame(1, $byHand->entityLinks()->count());
        });
        $this->get(route('knowledge.entities.show', $this->acme))->assertInertia(fn (Assert $page) => $page->where('find', null));
    }

    public function test_a_whole_kind_is_looked_for_at_once_and_again_links_nothing_twice(): void
    {
        Tenancy::for($this->account, function (): void {
            app(EntityCatalog::class)->create($this->client, 'Beta');
            KnowledgeFact::factory()->create(['statement' => 'Acme en Beta werken samen.']);
        });
        $this->judges(['werken samen' => 0.9]);

        $this->post(route('knowledge.link-runs.type', $this->client))->assertSessionHasNoErrors();
        $this->post(route('knowledge.link-runs.type', $this->client))->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame(2, EntityLink::query()->count()));
    }

    public function test_it_is_for_administrators_and_within_the_account(): void
    {
        $theirs = Account::factory()->create();
        [$entity, $type, $run] = Tenancy::for($theirs, fn (): array => [Entity::factory()->create(), EntityType::factory()->create(), Run::factory()->create(['kind' => RunKind::Link])->refresh()]);

        $this->post(route('knowledge.link-runs.entity', $entity))->assertNotFound();
        $this->post(route('knowledge.link-runs.type', $type))->assertNotFound();
        $this->delete(route('knowledge.link-runs.destroy', $run))->assertNotFound();

        $this->actingAs(User::factory()->withAccount($this->account, isAdmin: false)->create());
        $this->post(route('knowledge.link-runs.entity', $this->acme))->assertForbidden();
        $this->post(route('knowledge.link-runs.type', $this->client))->assertForbidden();

        // Another kind of run is not taken back here.
        $own = Tenancy::for($this->account, fn () => Run::factory()->done()->create());
        $this->actingAs($this->admin)->delete(route('knowledge.link-runs.destroy', $own))->assertConflict();
    }

    /**
     * @param  array<string, float>  $sure  by words in it
     */
    private function judges(array $sure): void
    {
        EntityMatchJudge::fake(function (string $prompt) use ($sure): array {
            preg_match_all('/<item id="(N\d+)" entity="K\d+">(.*)<\/item>/', $prompt, $items, PREG_SET_ORDER);

            return ['items' => array_map(fn (array $item): array => [
                'id' => $item[1],
                'confidence' => collect($sure)->first(fn (float $confidence, string $words): bool => str_contains($item[2], $words)) ?? 0,
                'reason' => 'Omdat.',
            ], $items)];
        })->preventStrayPrompts();
    }
}
