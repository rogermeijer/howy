<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Answer;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Actions\AnswerQuestion;
use App\Services\Knowledge\Actions\LearnStatements;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntityRelations;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use App\Services\Knowledge\Review\ClaimRelease;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Knowledge\Search\FactHit;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\Passage;
use App\Services\Knowledge\Search\SearchQuery;
use App\Services\Knowledge\Search\SearchResult;
use App\Services\Knowledge\Translation\KnowledgeTranslation;
use App\Services\Runs\RunAgain;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * What knowledge is about decides what it is found for, what it is held
 * against and what an answer may use. Without a link it is about the whole
 * organisation.
 */
class EntityKnowledgeTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private const string RULE = 'Klanten betalen binnen 30 dagen.';

    private const string ACME = 'Acme betaalt binnen 60 dagen.';

    private const string BETA = 'Beta betaalt binnen 14 dagen.';

    private Account $account;

    private User $admin;

    private Email $email;

    private Entity $acme;

    private Entity $beta;

    private EntityType $type;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Queue::fake();
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        config(['knowledge.search.min_similarity' => 0.05, 'knowledge.search.min_similarity_vector_only' => 0.05, 'knowledge.review.min_similarity' => 0.05]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function (): void {
            $this->type = EntityType::factory()->create(['name' => 'Klant']);
            $this->acme = Entity::factory()->create(['entity_type_id' => $this->type->id, 'name' => 'Acme']);
            $this->beta = Entity::factory()->create(['entity_type_id' => $this->type->id, 'name' => 'Beta']);
            $this->email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'subject' => 'Over betalen']);
        });
    }

    public function test_search_finds_what_is_in_scope_and_says_what_it_is_about(): void
    {
        [$rule, $acme, $beta] = $this->known();

        $this->assertEqualsCanonicalizing([$rule->id, $acme->id, $beta->id], $this->facts(new SearchQuery('betalen betaalt dagen')));
        $this->assertSame([$rule->id], $this->facts(new SearchQuery('betalen betaalt dagen', entityIds: [])));
        $this->assertEqualsCanonicalizing([$rule->id, $acme->id], $this->facts(new SearchQuery('betalen betaalt dagen', entityIds: [$this->acme->id])));
        $this->assertSame([$acme->id], $this->facts(new SearchQuery('betalen betaalt dagen', entityIds: [$this->acme->id], companyWide: false)));

        $hits = collect($this->search(new SearchQuery('betalen betaalt dagen'))->facts)->keyBy('id');
        $this->assertSame([], $hits[$rule->id]->entities);
        $this->assertSame([$this->acme->id => 'Acme'], $hits[$acme->id]->entities);
    }

    public function test_a_document_about_one_is_not_read_from_for_another(): void
    {
        [$general, $contract] = Tenancy::for($this->account, function (): array {
            $documents = array_map(function (string $content): Document {
                $document = Document::factory()->withVersion()->create();
                $section = DocumentSection::factory()->create(['document_id' => $document->id, 'document_version_id' => $document->current_version_id]);
                KnowledgeChunk::factory()->create(['section_id' => $section->id, 'content' => $content]);

                return $document;
            }, ['Facturen gaan op de eerste van de maand weg.', 'Facturen aan Acme gaan per kwartaal weg.']);

            app(EntityLinks::class)->link($this->acme, DocumentVersion::query()->findOrFail($documents[1]->current_version_id));

            return $documents;
        });

        $found = fn (?array $ids): array => array_map(fn (Passage $passage): int => $passage->documentId, $this->search(new SearchQuery('facturen', entityIds: $ids))->passages);

        $this->assertEqualsCanonicalizing([$general->id, $contract->id], $found(null));
        $this->assertSame([$general->id], $found([]));
        $this->assertSame([$general->id], $found([$this->beta->id]));
        $this->assertEqualsCanonicalizing([$general->id, $contract->id], $found([$this->acme->id]));

        $passage = collect($this->search(new SearchQuery('facturen'))->passages)->firstWhere('documentId', $contract->id);
        $this->assertSame([$this->acme->id => 'Acme'], $passage?->entities);
    }

    public function test_knowledge_is_shared_one_relation_away_from_either_side(): void
    {
        [$project, $other] = Tenancy::for($this->account, function (): array {
            $type = EntityType::factory()->create();
            [$project, $other] = [Entity::factory()->create(['entity_type_id' => $type->id]), Entity::factory()->create(['entity_type_id' => $type->id])];
            $sharing = EntityRelationType::factory()->create(['shares_knowledge' => true]);
            $this->relate($sharing, $project, $this->acme);
            $this->relate($sharing, $other, $this->acme);
            $this->relate(EntityRelationType::factory()->create(['shares_knowledge' => false]), $project, $this->beta);

            return [$project, $other];
        });

        Tenancy::for($this->account, function () use ($project, $other): void {
            $relations = app(EntityRelations::class);
            // The client, not the client's other project, nor who shares nothing.
            $this->assertSame([$this->acme->id], $relations->sharing([$project->id]));
            $this->assertEqualsCanonicalizing([$project->id, $other->id], $relations->sharing([$this->acme->id]));
            $this->assertSame([], $relations->sharing([$this->beta->id]));
            $this->assertSame([], $relations->sharing([]));
        });
    }

    public function test_what_differs_for_one_is_an_exception_and_the_rule_stays(): void
    {
        [$rule, , $beta] = $this->known(acme: false);
        $this->verdicts('contradicts', $rule);

        $statement = $this->learn(self::ACME, $this->acme);

        Tenancy::for($this->account, function () use ($statement, $rule): void {
            $this->assertSame(StatementVerdict::Exception, $statement->verdict);
            $this->assertSame($rule->id, $statement->existing_fact_id);
            $this->assertSame(RunOutcome::Added, $statement->run->outcome);
            // What the statement is about, its fact is about.
            $this->assertSame([$this->acme->id], $statement->fact?->entityLinks()->pluck('entity_id')->all());
        });

        // The client's own name goes along, another client's facts do not.
        FactConflictChecker::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'about="Acme"')
            && str_contains($prompt->prompt, 'scope="company"')
            && str_contains($prompt->prompt, self::RULE)
            && ! str_contains($prompt->prompt, $beta->statement));

        $run = Tenancy::for($this->account, fn () => $statement->run);
        $page = $this->checkPage($this->admin, $run);
        $this->assertSame([], $page['conflicts']);
        $this->assertSame('Acme', $page['text']['facts'][0]['about'][0]['name']);
        $this->assertSame(self::RULE, $page['text']['facts'][0]['exception']['rule']['statement']);

        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($statement, $rule): void {
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
            $this->assertSame(FactStatus::Supplementary, $statement->refresh()->fact?->status);
        });

        // And its page says so.
        $this->get(route('knowledge.entities.show', $this->acme))->assertInertia(fn (Assert $page) => $page->where('facts.data.0.rule', self::RULE));
    }

    public function test_the_same_one_can_still_contradict(): void
    {
        [, $acme] = $this->known();
        $this->verdicts('exception', $acme);

        $statement = $this->learn('Acme betaalt binnen 45 dagen.', $this->acme);

        // Within one scope there are no exceptions, whatever the model says.
        $this->assertSame(StatementVerdict::Conflict, $statement->verdict);

        $run = Tenancy::for($this->account, fn () => $statement->run);
        $this->assertCount(1, $this->checkPage($this->admin, $run)['conflicts']);
        $this->chooseOnPage($this->admin, $run, ["k{$acme->id}" => 'new'])->assertSessionHasNoErrors();
        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame(FactStatus::Expired, $acme->refresh()->status));
    }

    public function test_what_is_about_the_whole_organisation_is_not_held_against_one(): void
    {
        [, $acme] = $this->known(rule: false, beta: false);

        // The same words, of something else: not known yet.
        $statement = $this->learn(self::ACME, null);

        $this->assertSame(StatementVerdict::New, $statement->verdict);
        $this->assertNotSame($acme->id, $statement->fact_id);
        FactConflictChecker::assertNeverPrompted();
    }

    public function test_the_same_words_about_another_are_another_fact(): void
    {
        $this->known(rule: false, beta: false);

        $this->assertSame(StatementVerdict::New, $this->learn(self::ACME, $this->beta)->verdict);
        $this->assertSame(StatementVerdict::Duplicate, $this->learn(self::ACME, $this->acme)->verdict);
    }

    public function test_a_duplicate_across_scopes_is_new(): void
    {
        [$rule] = $this->known(acme: false, beta: false);
        $this->verdicts('duplicate', $rule);

        $this->assertSame(StatementVerdict::New, $this->learn('Acme betaalt binnen 30 dagen.', $this->acme)->verdict);
    }

    public function test_without_anything_in_particular_the_check_is_as_it_was(): void
    {
        $plain = new FactConflictChecker;
        $this->assertStringNotContainsString('exception', $plain->instructions());
        $this->assertStringContainsString('exception', (new FactConflictChecker(entities: true))->instructions());
        $this->assertStringNotContainsString('scope="company"', (new QuestionAnswerer)->instructions());

        $this->known(acme: false, beta: false);
        $this->learn('Klanten betalen binnen 40 dagen.', null);

        FactConflictChecker::assertPrompted(fn ($prompt): bool => ! str_contains($prompt->prompt, 'scope=') && ! str_contains($prompt->prompt, 'about='));
    }

    public function test_a_documents_facts_are_held_against_what_they_are_about(): void
    {
        [$rule, , $beta] = $this->known(acme: false);
        [$version, $fact] = $this->document(self::ACME, $this->acme);
        $this->verdicts('contradicts', $rule);

        Tenancy::for($this->account, function () use ($version, $fact, $rule): void {
            $counts = app(FactReconciler::class)->reconcile($version);

            $this->assertSame(1, $counts['exception']);
            $this->assertSame('exception', $fact->refresh()->review_verdict);
            $this->assertSame($rule->id, $fact->related_fact_id);
        });

        FactConflictChecker::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'about="Acme"') && ! str_contains($prompt->prompt, $beta->statement));
    }

    public function test_saying_what_a_waiting_fact_is_about_makes_its_conflict_an_exception(): void
    {
        [$rule] = $this->known(acme: false, beta: false);
        [$version, $fact] = $this->document(self::ACME, null, ['review_verdict' => 'conflict', 'related_fact_id' => $rule->id, 'review_holds' => 'new', 'review_explanation' => 'Het nieuwe geldt, want het is recenter.']);
        $run = $this->runOf($version);

        $this->assertCount(1, $this->checkPage($this->admin, $run)['conflicts']);

        $this->actingAs($this->admin)->post(route('knowledge.entity-links.fact', $fact), ['entity_id' => $this->acme->id]);

        $page = $this->checkPage($this->admin, $run);
        $this->assertSame([], $page['conflicts']);
        $this->assertSame(self::RULE, $page['documents'][0]['groups'][0]['facts'][0]['exception']['rule']['statement']);
        // Which side holds is no question any more.
        $this->assertNull($page['documents'][0]['groups'][0]['facts'][0]['exception']['explanation']);

        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($rule, $fact): void {
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
            $this->assertNotSame(FactStatus::Proposed, $fact->refresh()->status);
        });
    }

    public function test_an_exception_that_turns_out_to_be_about_everyone_has_to_be_chosen_about(): void
    {
        [$rule] = $this->known(acme: false, beta: false);
        [$version, $fact] = $this->document('Klanten betalen binnen 60 dagen.', $this->acme, ['review_verdict' => 'exception', 'related_fact_id' => $rule->id]);
        $run = $this->runOf($version);
        $link = Tenancy::for($this->account, fn () => EntityLink::query()->where('knowledge_fact_id', $fact->id)->sole());

        $this->actingAs($this->admin)->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company'])->assertSessionHasNoErrors();

        $conflict = $this->checkPage($this->admin, $run)['conflicts'][0];
        $this->assertNull($conflict['suggestion']);

        $this->chooseOnPage($this->admin, $run, ["k{$rule->id}" => 'new'])->assertSessionHasNoErrors();
        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame($fact->id, $rule->refresh()->superseded_by_id));
    }

    public function test_a_duplicate_that_is_about_something_else_stays_a_fact_of_its_own(): void
    {
        [$rule] = $this->known(acme: false, beta: false);
        [$version, $fact] = $this->document('Klanten betalen in 30 dagen.', null, ['review_verdict' => 'duplicate', 'related_fact_id' => $rule->id]);
        $this->actingAs($this->admin)->post(route('knowledge.entity-links.fact', $fact), ['entity_id' => $this->acme->id]);

        $this->approveOnPage($this->admin, $this->runOf($version))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($rule, $fact): void {
            $this->assertNotNull($fact->fresh());
            // The rule still holds for everyone.
            $this->assertSame(0, $rule->entityLinks()->count());
        });
    }

    public function test_a_duplicate_takes_what_it_is_about_along(): void
    {
        [, $acme] = $this->known(rule: false, beta: false);
        [$version, $fact] = $this->document('Acme betaalt in 60 dagen.', $this->acme, ['review_verdict' => 'duplicate', 'related_fact_id' => $acme->id]);
        Tenancy::for($this->account, fn () => app(EntityLinks::class)->link($this->beta, $fact));

        $this->approveOnPage($this->admin, $this->runOf($version))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($acme, $fact): void {
            $this->assertNull($fact->fresh());
            $this->assertEqualsCanonicalizing([$this->acme->id, $this->beta->id], $acme->entityLinks()->pluck('entity_id')->all());
        });
    }

    public function test_an_exception_to_a_rule_that_is_turned_down_is_simply_new(): void
    {
        Tenancy::for($this->account, function (): void {
            $rule = $this->fact(self::RULE, null, FactStatus::Proposed);
            $fact = $this->fact(self::ACME, $this->acme, FactStatus::Proposed, ['review_verdict' => 'exception', 'related_fact_id' => $rule->id]);
            $this->mailRead($this->email, RunOutcome::Added, statements: [[
                'statement' => 'Acme betaalt pas na 60 dagen.', 'verdict' => StatementVerdict::Exception, 'existing_fact_id' => $rule->id, 'existing_statement' => self::RULE,
                'fact_id' => $this->fact('Acme betaalt pas na 60 dagen.', $this->acme, FactStatus::Proposed)->id,
            ]]);

            app(ClaimRelease::class)->release([$rule->id]);

            $this->assertSame('new', $fact->refresh()->review_verdict);
            $statement = Statement::query()->sole();
            $this->assertSame(StatementVerdict::New, $statement->verdict);
            $this->assertNull($statement->existing_fact_id);
            $this->assertNotNull($statement->fact_id);
        });
    }

    public function test_facts_that_say_the_same_are_merged_only_when_they_are_about_the_same(): void
    {
        Tenancy::for($this->account, function (): void {
            $facts = [
                $this->fact(self::RULE, null),
                $this->fact(self::RULE, null),
                $this->fact(self::RULE, $this->acme),
                $this->fact(self::RULE, $this->beta),
            ];

            app(KnowledgeTranslation::class)->run();

            $this->assertSame([$facts[0]->id, $facts[2]->id, $facts[3]->id], KnowledgeFact::query()->orderBy('id')->pluck('id')->all());
        });
    }

    public function test_an_answer_uses_what_it_is_asked_about_what_shares_with_it_and_the_rules(): void
    {
        $this->known();

        $answer = Tenancy::for($this->account, function (): Answer {
            $project = Entity::factory()->create(['name' => 'Zomer']);
            $this->fact('Zomer wordt betaald in twee termijnen, niet in dagen.', $project);
            $this->relate(EntityRelationType::factory()->create(['shares_knowledge' => true]), $project, $this->acme);

            return $this->ask('Binnen hoeveel dagen betaalt Zomer?', [$project->id]);
        });

        QuestionAnswerer::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '<question about="Zomer">')
            && str_contains($prompt->prompt, 'about="Zomer">'."\n".'Zomer wordt betaald')
            && str_contains($prompt->prompt, 'about="Acme">'."\n".self::ACME)
            && str_contains($prompt->prompt, 'scope="company">'."\n".self::RULE)
            && ! str_contains($prompt->prompt, self::BETA));

        $this->actingAs($this->admin)->get(route('inbox.runs.show', $answer->run_id).'?run='.$answer->run_id)
            ->assertInertia(fn (Assert $page) => $page->where('sheet.run.details.answer.about.0.name', 'Zomer'));
    }

    public function test_a_question_about_nothing_in_particular_is_told_what_each_source_is_about(): void
    {
        $this->known();

        Tenancy::for($this->account, fn () => $this->ask('Binnen hoeveel dagen betalen klanten?', null));

        QuestionAnswerer::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, "<question>\n")
            && str_contains($prompt->prompt, 'about="Acme">'."\n".self::ACME)
            && str_contains($prompt->prompt, 'about="Beta">'."\n".self::BETA)
            && str_contains($prompt->prompt, 'scope="company">'."\n".self::RULE));
    }

    public function test_asking_again_asks_about_the_same_and_merging_takes_it_along(): void
    {
        Tenancy::for($this->account, function (): void {
            $answer = $this->ask('Binnen hoeveel dagen betaalt Acme?', [$this->acme->id]);
            $answer->run->update(['email_id' => $this->email->id, 'status' => RunStatus::Done]);

            app(RunAgain::class)->start($answer->run->refresh(), $this->admin);
            $this->assertSame([[$this->acme->id], [$this->acme->id]], Answer::query()->orderBy('id')->get()->pluck('entity_ids')->all());

            app(EntityCatalog::class)->merge($this->acme, $this->beta);
            $this->assertSame([[$this->beta->id], [$this->beta->id]], Answer::query()->orderBy('id')->get()->pluck('entity_ids')->all());
        });
    }

    public function test_learning_again_keeps_what_a_statement_is_about(): void
    {
        Tenancy::for($this->account, function (): void {
            $this->mailRead($this->email, RunOutcome::Added, statements: [['statement' => self::ACME, 'content_hash' => FactWriter::hash(self::ACME)]]);
            $statement = Statement::query()->sole();
            app(EntityLinks::class)->link($this->acme, $statement);

            app(RunAgain::class)->start($statement->run, $this->admin);

            $copy = Statement::query()->latest('id')->firstOrFail();
            $this->assertNotSame($statement->id, $copy->id);
            $this->assertSame([$this->acme->id], $copy->entityLinks()->pluck('entity_id')->all());
        });
    }

    public function test_the_profile_is_about_the_whole_organisation(): void
    {
        Tenancy::for($this->account, function (): void {
            $mail = ['source_type' => 'email', 'source_id' => $this->email->id, 'section_id' => null, 'document_id' => null, 'document_version_id' => null];
            $this->fact(self::RULE, null, attributes: $mail);
            $this->fact(self::ACME, $this->acme, attributes: $mail);
            $general = Document::factory()->withVersion()->create(['title' => 'Voorwaarden']);
            $contract = Document::factory()->withVersion()->create(['title' => 'Contract Acme']);
            app(EntityLinks::class)->link($this->acme, DocumentVersion::query()->findOrFail($contract->current_version_id));

            $material = app(KnowledgeProfileWriter::class)->material(6000);
            $this->assertStringContainsString(self::RULE, $material);
            $this->assertStringContainsString($general->title, $material);
            $this->assertStringNotContainsString('Acme', $material);
            $this->assertStringNotContainsString('kept_track_of', $material);

            $this->account->forceFill(['entity_awareness' => true])->save();
        });

        Tenancy::for($this->account->refresh(), fn () => $this->assertStringContainsString("<kept_track_of>\nKlant\n</kept_track_of>", app(KnowledgeProfileWriter::class)->material(6000)));
    }

    public function test_searching_can_be_about_one_or_about_the_whole_organisation(): void
    {
        $this->known();
        $this->actingAs($this->admin);
        $statements = fn (Assert $page): array => array_column($page->toArray()['props']['result']['facts'], 'statement');

        $this->get(route('knowledge.search', ['q' => 'betalen betaalt dagen']))->assertInertia(function (Assert $page) use ($statements): void {
            $this->assertCount(3, $statements($page));
            $page->where('canScope', true)->where('query.about', null);
        });

        $this->get(route('knowledge.search', ['q' => 'betalen betaalt dagen', 'about' => $this->acme->id]))->assertInertia(function (Assert $page) use ($statements): void {
            // Its own first, then what holds for everyone.
            $this->assertSame([self::ACME, self::RULE], $statements($page));
            $page->where('query.about.name', 'Acme')->where('result.facts.0.about.0.name', 'Acme');
        });

        $this->get(route('knowledge.search', ['q' => 'betalen betaalt dagen', 'about' => 'company']))->assertInertia(function (Assert $page) use ($statements): void {
            $this->assertSame([self::RULE], $statements($page));
        });

        $theirs = Tenancy::for(Account::factory()->create(), fn () => Entity::factory()->create());
        $this->get(route('knowledge.search', ['q' => 'betalen', 'about' => $theirs->id]))->assertNotFound();
    }

    public function test_its_page_can_also_show_what_shares_knowledge_with_it(): void
    {
        $this->known();
        $project = Tenancy::for($this->account, function (): Entity {
            $project = Entity::factory()->create(['name' => 'Zomer']);
            $this->relate(EntityRelationType::factory()->create(['shares_knowledge' => true]), $project, $this->acme);

            return $project;
        });

        $this->actingAs($this->admin);
        $this->get(route('knowledge.entities.show', $project))->assertInertia(fn (Assert $page) => $page->where('sharing.0.name', 'Acme')->where('related', false)->has('facts.data', 0));
        $this->get(route('knowledge.entities.show', [$project, 'related' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('related', true)
            ->where('facts.data.0.statement', self::ACME)
            ->where('facts.data.0.linkId', null));
        $this->get(route('knowledge.entities.show', [$this->beta, 'related' => 1]))->assertInertia(fn (Assert $page) => $page->where('related', false)->has('facts.data', 1));
    }

    /**
     * @return array{KnowledgeFact, KnowledgeFact, KnowledgeFact}
     */
    private function known(bool $rule = true, bool $acme = true, bool $beta = true): array
    {
        return Tenancy::for($this->account, fn (): array => [
            $rule ? $this->fact(self::RULE, null) : new KnowledgeFact,
            $acme ? $this->fact(self::ACME, $this->acme) : new KnowledgeFact,
            $beta ? $this->fact(self::BETA, $this->beta) : new KnowledgeFact,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fact(string $statement, ?Entity $about, FactStatus $status = FactStatus::Core, array $attributes = []): KnowledgeFact
    {
        $fact = KnowledgeFact::factory()->create([
            'statement' => $statement,
            'content_hash' => FactWriter::hash($statement),
            'status' => $status,
            'embedding' => $this->fakeVector($statement, (int) config('knowledge.embeddings.dimensions')),
            ...$attributes,
        ]);

        if ($about !== null) {
            app(EntityLinks::class)->link($about, $fact);
        }

        return $fact;
    }

    /**
     * A waiting document that says one thing.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{DocumentVersion, KnowledgeFact}
     */
    private function document(string $statement, ?Entity $about, array $attributes = []): array
    {
        return Tenancy::for($this->account, function () use ($statement, $about, $attributes): array {
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $section = DocumentSection::factory()->create(['document_id' => $version->document_id, 'document_version_id' => $version->id]);

            return [$version, $this->fact($statement, $about, FactStatus::Proposed, ['section_id' => $section->id, ...$attributes])];
        });
    }

    /**
     * A mail that says one thing, learned from.
     */
    private function learn(string $text, ?Entity $about): Statement
    {
        return Tenancy::for($this->account, function () use ($text, $about): Statement {
            $email = Email::factory()->create(['mailbox_id' => $this->email->mailbox_id]);
            $read = Run::factory()->reading($email)->done()->create();
            $run = Run::factory()->reading($email)->childOf($read)->done()->create(['kind' => RunKind::Learn]);
            $statement = Statement::factory()->for($run)->create(['statement' => $text, 'content_hash' => FactWriter::hash($text), 'verdict' => null, 'review' => null]);

            if ($about !== null) {
                app(EntityLinks::class)->link($about, $statement);
            }

            app(LearnStatements::class)->learn($run, $email, 'nl', null, new Collection);

            return $statement->refresh()->load(['run', 'fact']);
        });
    }

    /**
     * @param  list<int>|null  $about
     */
    private function ask(string $question, ?array $about): Answer
    {
        $run = Run::factory()->create(['kind' => RunKind::Answer]);
        $answer = Answer::factory()->for($run)->create(['question' => $question, 'entity_ids' => $about]);
        app(AnswerQuestion::class)->answer($run, $answer, 'nl');

        return $answer->refresh();
    }

    private function verdicts(string $verdict, KnowledgeFact $existing): void
    {
        FactConflictChecker::fake(function (string $prompt) use ($verdict, $existing): array {
            preg_match_all('/<statement id="(N\d+)"/', $prompt, $ids);

            return ['verdicts' => array_map(fn (string $id): array => ['id' => $id, 'verdict' => $verdict, 'existing_fact_id' => $existing->id, 'explanation' => 'Een andere termijn.', 'holds' => 'unsure'], $ids[1])];
        })->preventStrayPrompts();
    }

    private function relate(EntityRelationType $type, Entity $from, Entity $to): void
    {
        EntityRelation::create(['entity_relation_type_id' => $type->id, 'from_entity_id' => $from->id, 'to_entity_id' => $to->id, 'origin' => 'manual']);
    }

    private function search(SearchQuery $query): SearchResult
    {
        return Tenancy::for($this->account, fn () => app(KnowledgeSearch::class)->search($query));
    }

    /**
     * @return list<int>
     */
    private function facts(SearchQuery $query): array
    {
        return array_map(fn (FactHit $hit): int => $hit->id, $this->search($query)->facts);
    }
}
