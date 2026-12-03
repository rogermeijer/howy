<?php

namespace Tests\Feature\Knowledge;

use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\FactStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Facts\FactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * Taking a client off knowledge asks what it is about then. Nothing becomes
 * company knowledge, or another client's, by itself: it is held against what
 * holds there first, and where it contradicts something, the check page asks
 * which holds. Until then it stays where it was. The answer is kept.
 */
class EntityCorrectionTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private const string RULE = 'Klanten betalen binnen 30 dagen.';

    private const string ACME = 'Acme betaalt binnen 60 dagen.';

    private Account $account;

    private User $admin;

    private Entity $acme;

    private Entity $beta;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        config(['knowledge.review.min_similarity' => 0.05]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function (): void {
            $type = EntityType::factory()->create(['name' => 'Klant']);
            $this->acme = Entity::factory()->create(['entity_type_id' => $type->id, 'name' => 'Acme']);
            $this->beta = Entity::factory()->create(['entity_type_id' => $type->id, 'name' => 'Beta']);
        });
    }

    public function test_a_fact_that_contradicts_nothing_becomes_company_knowledge_once_it_is_judged(): void
    {
        $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);

        $this->correct($fact, ['answer' => 'company'])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact): void {
            $this->assertSame([], $fact->entityLinks()->pluck('entity_id')->all());

            $correction = KnowledgeCorrection::query()->sole();
            $this->assertSame(CorrectionStatus::Applied, $correction->status);
            $this->assertSame(RunKind::Correct, $correction->run?->kind);
            $this->assertSame(RunOutcome::Corrected, $correction->run?->outcome);
        });

        // Held against what the whole organisation holds.
        FactConflictChecker::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, self::ACME) && str_contains($prompt->prompt, self::RULE));
    }

    public function test_a_contradiction_waits_on_the_check_page_and_the_fact_stays_where_it_was(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, 'new');

        $this->correct($fact, ['answer' => 'company']);

        $run = $this->correctionRun();
        Tenancy::for($this->account, function () use ($fact): void {
            $this->assertSame(CorrectionStatus::Waiting, KnowledgeCorrection::query()->sole()->status);
            $this->assertSame([$this->acme->id], $fact->entityLinks()->pluck('entity_id')->all());
        });

        $this->actingAs($this->admin)->get(route('knowledge.approvals'))->assertInertia(fn (Assert $page) => $page
            ->has('contributions', 1)
            ->where('contributions.0.correction', true)
            ->where('contributions.0.conflicts', 1));

        $page = $this->page($run);
        $this->assertSame('move', $page['conflicts'][0]['suggestion']);
        $this->assertSame(self::RULE, $page['conflicts'][0]['known']['statement']);
        $this->assertSame(0, $page['open']);

        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $page['seen']])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact, $rule): void {
            $this->assertSame([], $fact->entityLinks()->pluck('entity_id')->all());
            $this->assertSame(FactStatus::Expired, $rule->refresh()->status);
            $this->assertSame($fact->id, $rule->superseded_by_id);
            $this->assertSame(CorrectionStatus::Applied, KnowledgeCorrection::query()->sole()->status);
        });
    }

    public function test_keeping_the_known_one_leaves_the_fact_where_it_was(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, 'new');
        $this->correct($fact, ['answer' => 'company']);
        $run = $this->correctionRun();

        $this->actingAs($this->admin)->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $fact->id, 'choice' => 'keep'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $this->page($run)['seen']])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact, $rule): void {
            $this->assertSame([$this->acme->id], $fact->entityLinks()->pluck('entity_id')->all());
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
        });
    }

    public function test_without_a_suggestion_someone_chooses_and_it_can_be_ignored(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, null);
        $this->correct($fact, ['answer' => 'company']);
        $run = $this->correctionRun();

        $this->assertSame(1, $this->page($run)['open']);
        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $this->page($run)['seen']])->assertSessionHasErrors('open');

        $this->actingAs($this->admin)->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $fact->id, 'choice' => 'ignore']);
        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $this->page($run)['seen']])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact, $rule): void {
            $this->assertSame(FactStatus::Ignored, $fact->refresh()->status);
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
        });
    }

    public function test_what_was_seen_is_what_is_approved(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, 'new');
        $this->correct($fact, ['answer' => 'company']);
        $run = $this->correctionRun();
        $seen = $this->page($run)['seen'];

        // Someone else chose meanwhile.
        $this->actingAs($this->admin)->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $fact->id, 'choice' => 'keep']);

        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])->assertSessionHasErrors('seen');
        Tenancy::for($this->account, fn () => $this->assertSame(CorrectionStatus::Waiting, KnowledgeCorrection::query()->sole()->status));
    }

    public function test_keeping_it_all_out_leaves_everything_as_it_was(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, 'new');
        $this->correct($fact, ['answer' => 'company']);
        $run = $this->correctionRun();

        $this->actingAs($this->admin)->post(route('knowledge.contributions.reject', $run), ['seen' => $this->page($run)['seen']])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact, $rule): void {
            $this->assertSame([$this->acme->id], $fact->entityLinks()->pluck('entity_id')->all());
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
            $this->assertSame(CorrectionStatus::Dropped, KnowledgeCorrection::query()->sole()->status);
        });
    }

    public function test_about_another_one_is_held_against_what_that_one_holds(): void
    {
        $beta = $this->fact('Beta betaalt binnen 14 dagen.', $this->beta);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $beta, 'known');

        $this->correct($fact, ['answer' => 'other', 'entity_id' => $this->beta->id]);

        FactConflictChecker::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'about="Beta"'));
        $this->assertSame('keep', $this->page($this->correctionRun())['conflicts'][0]['suggestion']);
    }

    public function test_about_another_one_moves_it_there_when_nothing_contradicts_it(): void
    {
        $fact = $this->fact(self::ACME, $this->acme);

        $this->correct($fact, ['answer' => 'other', 'entity_id' => $this->beta->id])->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame([$this->beta->id], $fact->entityLinks()->pluck('entity_id')->all()));
    }

    public function test_taking_off_one_of_several_is_done_at_once(): void
    {
        $fact = $this->fact(self::ACME, $this->acme);
        Tenancy::for($this->account, fn () => app(EntityLinks::class)->link($this->beta, $fact));

        $this->correct($fact, ['answer' => 'company'])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact): void {
            $this->assertSame([$this->beta->id], $fact->entityLinks()->pluck('entity_id')->all());
            $this->assertNull(KnowledgeCorrection::query()->sole()->run_id);
        });
        FactConflictChecker::assertNeverPrompted();
    }

    public function test_a_document_takes_its_facts_about_it_along(): void
    {
        [$document, $version, $facts] = $this->document();

        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('document_version_id', $version->id)->sole());
        $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company', 'with_facts' => true])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version, $facts): void {
            $this->assertSame(0, $version->entityLinks()->count());
            $this->assertSame(0, EntityLink::query()->whereIn('knowledge_fact_id', array_map(fn (KnowledgeFact $fact): int => $fact->id, $facts))->count());
        });
    }

    public function test_a_document_can_go_without_its_facts(): void
    {
        [, $version, $facts] = $this->document();

        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('document_version_id', $version->id)->sole());
        $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company', 'with_facts' => false])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version, $facts): void {
            $this->assertSame(0, $version->entityLinks()->count());
            $this->assertSame([$this->acme->id], $facts[0]->entityLinks()->pluck('entity_id')->all());
        });
        FactConflictChecker::assertNeverPrompted();
    }

    public function test_what_it_is_not_about_is_not_linked_again_by_itself(): void
    {
        [$document, $version, $facts] = $this->document();
        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('document_version_id', $version->id)->sole());
        $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company', 'with_facts' => true]);

        [$email, $other] = Tenancy::for($this->account, function (): array {
            $mailbox = Mailbox::factory()->create();
            $thread = ['mailbox_id' => $mailbox->id, 'provider_thread_id' => 'draad'];

            return [Email::factory()->create($thread), Email::factory()->create($thread)];
        });
        Tenancy::for($this->account, fn () => app(EntityLinks::class)->link($this->acme, $email));
        $thread = Tenancy::for($this->account, fn () => EntityLink::query()->where('email_id', $email->id)->sole());
        $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $thread), ['answer' => 'company'])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($document, $facts, $other): void {
            $links = app(EntityLinks::class);
            $next = DocumentVersion::factory()->create(['document_id' => $document->id, 'version_number' => 2]);

            $this->assertTrue($links->denied($this->acme->id, $next));
            $this->assertTrue($links->denied($this->acme->id, $facts[0]));
            $this->assertTrue($links->denied($this->acme->id, $other));
            $this->assertFalse($links->denied($this->beta->id, $next));
            $this->assertSame(0, EntityLink::query()->whereNotNull('email_id')->count());
        });
    }

    public function test_ignoring_a_fact_keeps_it_out_of_everything_until_it_is_put_back(): void
    {
        $fact = $this->fact(self::ACME, $this->acme);

        $this->correct($fact, ['answer' => 'outside'])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact): void {
            $fact->refresh();
            $this->assertSame(FactStatus::Ignored, $fact->status);
            $this->assertSame('core', $fact->ignored_from);
            $this->assertSame($this->admin->id, $fact->ignored_by_user_id);
            // Not compared, not counted.
            $this->assertSame(0, KnowledgeFact::query()->whereIn('status', FactStatus::live())->count());
        });

        $this->actingAs($this->admin)->delete(route('knowledge.facts.restore', $fact))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($fact): void {
            $fact->refresh();
            $this->assertSame(FactStatus::Core, $fact->status);
            $this->assertNull($fact->ignored_at);
            $this->assertSame(CorrectionAnswer::Restore, KnowledgeCorrection::query()->latest('id')->firstOrFail()->answer);
        });
    }

    public function test_putting_back_is_held_against_what_holds_now(): void
    {
        $fact = $this->fact(self::RULE, null);
        $this->actingAs($this->admin)->post(route('knowledge.facts.ignore', $fact))->assertSessionHasNoErrors();

        // Meanwhile the organisation learned otherwise.
        $newer = $this->fact('Klanten betalen binnen 45 dagen.', null);
        $this->contradicts($fact, $newer, 'known');

        $this->actingAs($this->admin)->delete(route('knowledge.facts.restore', $fact));

        Tenancy::for($this->account, fn () => $this->assertSame(FactStatus::Ignored, $fact->refresh()->status));
        $run = $this->correctionRun();
        $this->actingAs($this->admin)->post(route('knowledge.contributions.approve', $run), ['seen' => $this->page($run)['seen']])->assertSessionHasNoErrors();

        // Howy thought the known one holds: it stays ignored.
        Tenancy::for($this->account, function () use ($fact, $newer): void {
            $this->assertSame(FactStatus::Ignored, $fact->refresh()->status);
            $this->assertSame(FactStatus::Core, $newer->refresh()->status);
        });
    }

    public function test_ignoring_a_document_takes_its_passages_and_what_only_it_states_along(): void
    {
        [$document, , $facts] = $this->document();
        [$only, $also] = $facts;
        Tenancy::for($this->account, function () use ($also): void {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]);
            $also->sources()->create(['kind' => 'mail', 'email_id' => $email->id, 'title' => 'Mail']);
        });

        $this->actingAs($this->admin)->post(route('knowledge.documents.ignore', $document))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($document, $only, $also): void {
            $this->assertTrue($document->refresh()->isIgnored());
            $this->assertSame(0, $document->currentVersion?->chunks()->where('is_current', true)->count() ?? 0);
            $this->assertSame(FactStatus::Ignored, $only->refresh()->status);
            $this->assertTrue($only->ignored_with_document);
            // A mail says it too: it still holds.
            $this->assertSame(FactStatus::Core, $also->refresh()->status);
        });

        $this->actingAs($this->admin)->get(route('knowledge.documents.show', $document))->assertInertia(fn (Assert $page) => $page
            ->where('ignored.by', $this->admin->name)
            ->where('document.ignored', true));

        $this->actingAs($this->admin)->delete(route('knowledge.documents.restore', $document))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($document, $only): void {
            $this->assertFalse($document->refresh()->isIgnored());
            $this->assertSame(FactStatus::Core, $only->refresh()->status);
        });
    }

    public function test_a_new_correction_replaces_one_that_still_waits(): void
    {
        $rule = $this->fact(self::RULE, null);
        $fact = $this->fact(self::ACME, $this->acme);
        $this->contradicts($fact, $rule, 'new');
        $this->correct($fact, ['answer' => 'company']);
        $first = $this->correctionRun();

        $this->correct($fact, ['answer' => 'outside']);

        Tenancy::for($this->account, function () use ($fact, $first): void {
            $this->assertSame(FactStatus::Ignored, $fact->refresh()->status);
            $this->assertSame(CorrectionStatus::Dropped, KnowledgeCorrection::query()->where('run_id', $first->id)->sole()->status);
        });
        $this->actingAs($this->admin)->get(route('knowledge.approvals'))->assertInertia(fn (Assert $page) => $page->has('contributions', 0));
    }

    public function test_a_folder_link_simply_goes_and_knowledge_is_never_just_unlinked(): void
    {
        $fact = $this->fact(self::ACME, $this->acme);
        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('knowledge_fact_id', $fact->id)->sole());

        $this->actingAs($this->admin)->delete(route('knowledge.entity-links.destroy', $link))->assertConflict();
    }

    public function test_a_status_check_never_lets_an_ignored_fact_count(): void
    {
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), "'!=', FactStatus::Expired")) {
                $offenders[] = $file->getPathname();
            }
        }

        // Ignored facts are gone too: use FactStatus::live() or gone().
        $this->assertSame([], $offenders);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function correct(KnowledgeFact $fact, array $data): TestResponse
    {
        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('knowledge_fact_id', $fact->id)->where('entity_id', $this->acme->id)->sole());

        return $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $link), $data);
    }

    private function fact(string $statement, ?Entity $about): KnowledgeFact
    {
        return Tenancy::for($this->account, function () use ($statement, $about): KnowledgeFact {
            $fact = KnowledgeFact::factory()->create([
                'statement' => $statement,
                'content_hash' => FactWriter::hash($statement),
                'embedding' => $this->fakeVector($statement, (int) config('knowledge.embeddings.dimensions')),
            ]);

            if ($about !== null) {
                app(EntityLinks::class)->link($about, $fact);
            }

            return $fact;
        });
    }

    /**
     * A published document about Acme, with two facts about Acme.
     *
     * @return array{Document, DocumentVersion, list<KnowledgeFact>}
     */
    private function document(): array
    {
        return Tenancy::for($this->account, function (): array {
            $document = Document::factory()->withVersion()->create(['title' => 'Contract Acme']);
            $version = DocumentVersion::query()->findOrFail($document->current_version_id);
            $section = DocumentSection::factory()->create(['document_id' => $document->id, 'document_version_id' => $version->id]);
            KnowledgeChunk::factory()->create(['section_id' => $section->id]);
            $links = app(EntityLinks::class);
            $links->link($this->acme, $version);

            $facts = array_map(function (string $statement) use ($section, $links): KnowledgeFact {
                $fact = KnowledgeFact::factory()->create(['section_id' => $section->id, 'statement' => $statement, 'content_hash' => FactWriter::hash($statement)]);
                $links->link($this->acme, $fact);

                return $fact;
            }, ['Acme krijgt korting op de huur.', 'Acme levert zelf de bekabeling.']);

            return [$document, $version, $facts];
        });
    }

    /**
     * The conflict check says the fact contradicts the known one, and which holds.
     */
    private function contradicts(KnowledgeFact $fact, KnowledgeFact $known, ?string $holds): void
    {
        FactConflictChecker::fake(function (string $prompt) use ($fact, $known, $holds): array {
            preg_match_all('/<statement id="([A-Z]\d+)"/', $prompt, $ids);

            return ['verdicts' => array_map(fn (string $id): array => $id === 'F'.$fact->id
                ? ['id' => $id, 'verdict' => 'contradicts', 'existing_fact_id' => $known->id, 'explanation' => 'De termijn verschilt.', 'holds' => $holds ?? 'unsure']
                : ['id' => $id, 'verdict' => 'new', 'existing_fact_id' => null, 'explanation' => ''], $ids[1])];
        })->preventStrayPrompts();
    }

    private function correctionRun(): Run
    {
        return Tenancy::for($this->account, fn (): Run => Run::query()->where('kind', RunKind::Correct)->latest('id')->firstOrFail());
    }

    /**
     * @return array<string, mixed>
     */
    private function page(Run $run): array
    {
        config(['inertia.ssr.enabled' => false]);

        $response = $this->actingAs($this->admin)->get(route('knowledge.contributions.show', $run));
        $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('knowledge/correction'));

        return $response->viewData('page')['props']['correction'];
    }
}
