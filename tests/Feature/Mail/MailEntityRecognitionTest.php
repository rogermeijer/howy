<?php

namespace Tests\Feature\Mail;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\FactStatus;
use App\Enums\InterpretationMode;
use App\Enums\RunTrigger;
use App\Enums\SenderAccess;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Answer;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Knowledge\Entities\EntityCandidate;
use App\Services\Knowledge\Entities\EntityCandidates;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntityNames;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Mail\Interpretation\EmailInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * Howy recognises in a mail which client or project it is about, fills in what
 * it thinks on the check page, and remembers what people say of it.
 */
class MailEntityRecognitionTest extends TestCase
{
    use ChecksContributions, FakesGmailSending, FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private Mailbox $mailbox;

    private User $admin;

    private EntityType $client;

    private EntityType $project;

    private Entity $acme;

    private Entity $mysteryland;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeGmailSend();
        $this->fakeKnowledgeAi();
        config(['knowledge.search.min_similarity' => 0.05, 'knowledge.search.min_similarity_vector_only' => 0.05]);

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->account->forceFill(['entity_awareness' => true])->save();
        $this->admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function (): void {
            $this->mailbox = Mailbox::factory()->create(['email_address' => 'kennis@licht.nl']);
            $this->client = EntityType::factory()->create(['name' => 'Klant', 'description' => 'Een organisatie waar we voor werken.', 'sort_order' => 1]);
            $this->project = EntityType::factory()->create(['name' => 'Project', 'sort_order' => 2]);
            $catalog = app(EntityCatalog::class);
            $this->acme = $catalog->create($this->client, 'Acme B.V.', aliases: ['Acme']);
            $catalog->identify($this->acme, EntityIdentifierKind::EmailDomain, 'acme.nl');
            $this->mysteryland = $catalog->create($this->project, 'Mysteryland', 'Festival in augustus');
        });
    }

    public function test_switched_off_the_model_is_asked_what_it_always_was(): void
    {
        $this->account->forceFill(['entity_awareness' => false])->save();
        $this->fakeMailAi(['intent' => 'other']);

        $this->read('Hoi', 'Acme en ML.');

        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'entity_types') && ! str_contains($prompt->prompt, 'Date:'));
        $this->assertStringNotContainsString('<entity_types>', (new EmailClassifier)->instructions());
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityMention::query()->count()));
    }

    public function test_the_model_sees_the_likeliest_ones_but_no_domain_or_address(): void
    {
        $this->fakeMailAi(['intent' => 'other', 'mentions' => []]);
        Tenancy::for($this->account, fn () => app(EntityLinks::class)->link($this->acme, KnowledgeFact::factory()->create(['statement' => 'Acme betaalt via inkoop@acme.nl in 60 dagen.'])));

        $this->read('Offerte', 'Voor Acme, zie jan@acme.nl.', ['cc' => [['name' => 'Jan', 'email' => 'jan@sales.acme.nl']]]);

        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '<type id="T1" name="Klant" new="allowed">')
            && str_contains($prompt->prompt, 'name="Acme B.V." also="Acme" matched="identifier name')
            && str_contains($prompt->prompt, '- Acme betaalt via [email] in 60 dagen.')
            && str_contains($prompt->prompt, 'Date: ')
            && ! str_contains($prompt->prompt, 'acme.nl')
            && ! str_contains($prompt->prompt, 'Mysteryland'));
    }

    public function test_what_is_certain_is_filled_in_and_linked_on_approval(): void
    {
        $this->tells('Acme B.V. betaalt binnen 60 dagen.', [['id' => 'M1', 'text' => 'Acme', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true]]);

        $email = $this->read('Betalen', 'Acme betaalt voortaan binnen 60 dagen.');

        $question = $this->checkPage($this->admin, $this->runOf($email))['questions'][0];
        $this->assertTrue($question['certain']);
        $this->assertFalse($question['open']);
        $this->assertSame('Acme B.V.', $question['entity']['name']);
        $this->assertSame(1, $question['statements']);
        // Not linked yet: nobody approved it.
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityLink::query()->whereNotNull('knowledge_fact_id')->count()));

        $this->approveOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($email): void {
            $fact = KnowledgeFact::query()->where('status', FactStatus::Supplementary)->sole();
            $this->assertSame([$this->acme->id], $fact->entityLinks()->pluck('entity_id')->all());
            $this->assertSame([$this->acme->id], Statement::query()->sole()->entityLinks()->pluck('entity_id')->all());
            // Its thread is about it too.
            $this->assertSame([$this->acme->id], $email->entityLinks()->pluck('entity_id')->all());
            $this->assertSame(0, EntityMentionTarget::query()->count());
            $this->assertNotNull(EntityMention::query()->sole()->settled_at);
            // Its overview is written from it.
            $this->assertSame('Overzicht.', $this->acme->refresh()->summary);
        });
    }

    public function test_an_abbreviation_is_a_guess_whatever_the_model_says_and_approving_it_makes_no_alias(): void
    {
        $this->tells('De opbouw van Mysteryland start op 18 augustus.', [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K1', 'certain' => true, 'reason' => 'De datum past.']]);

        $email = $this->read('Update ML', 'De opbouw start op 18 augustus.');

        $question = $this->checkPage($this->admin, $this->runOf($email))['questions'][0];
        $this->assertFalse($question['certain']);
        $this->assertSame('existing', $question['suggestion']);
        $this->assertSame('Mysteryland', $question['suggested']['name']);
        $this->assertSame('De datum past.', $question['reason']);

        $this->approveOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $this->assertSame(1, EntityLink::query()->whereNotNull('knowledge_fact_id')->where('entity_id', $this->mysteryland->id)->count());
            $this->assertSame(0, EntityIdentifier::query()->where('normalized_value', 'ml')->count());
        });

        // The answer is remembered, and told the next time.
        $this->fakeMailAi(['intent' => 'other', 'mentions' => []]);
        $this->read('ML', 'Nog iets over ML.');
        EmailClassifier::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '<mention text="ML" is="Mysteryland" times="1"/>'));
    }

    public function test_a_new_one_exists_only_after_approval(): void
    {
        $mention = ['id' => 'M1', 'text' => 'Getij Producties', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Getij Producties B.V.', 'aliases' => ['Getij']];
        $this->tells('Noor is contactpersoon van Getij Producties B.V.', [$mention]);
        $email = $this->read('Kennismaking', 'Ik sprak Noor van Getij Producties.');

        $page = $this->checkPage($this->admin, $this->runOf($email));
        $this->assertSame('new', $page['questions'][0]['suggestion']);
        $this->assertSame('Getij Producties B.V.', $page['questions'][0]['newName']);
        $this->assertSame('Getij Producties B.V.', $page['text']['facts'][0]['about'][0]['name']);
        Tenancy::for($this->account, fn () => $this->assertSame(2, Entity::query()->count()));

        $this->approveOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $entity = Entity::query()->where('name', 'Getij Producties B.V.')->sole();
            $this->assertSame($this->client->id, $entity->entity_type_id);
            $this->assertSame(EntityOrigin::Ai, $entity->origin);
            $this->assertEqualsCanonicalizing(['getij producties', 'getij'], $entity->identifiers()->pluck('normalized_value')->all());
            $this->assertSame(1, EntityLink::query()->where('entity_id', $entity->id)->whereNotNull('knowledge_fact_id')->count());
        });
    }

    public function test_kept_out_nothing_is_created(): void
    {
        $this->tells('Noor werkt bij Getij.', [['id' => 'M1', 'text' => 'Getij', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Getij']]);
        $email = $this->read('Kennismaking', 'Noor werkt bij Getij.');

        $this->rejectOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $this->assertSame(0, Entity::query()->where('name', 'Getij')->count());
            $this->assertSame(0, EntityMention::query()->whereNotNull('settled_at')->count());
        });
    }

    public function test_a_new_one_that_is_there_already_or_of_a_kind_without_new_ones_is_not_made(): void
    {
        Tenancy::for($this->account, fn () => $this->project->update(['ai_may_propose' => false]));

        $this->tells('Iets over drie namen.', [
            ['id' => 'M1', 'text' => 'acme bv', 'type' => 'T1', 'is' => 'new', 'new_name' => 'ACME BV'],
            ['id' => 'M2', 'text' => 'Lichtjesnacht', 'type' => 'T2', 'is' => 'new', 'new_name' => 'Lichtjesnacht'],
            // Spelled a little differently.
            ['id' => 'M3', 'text' => 'Acmee', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Acmee'],
            // Not offered: not believed.
            ['id' => 'M4', 'text' => 'Zomer', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K9', 'certain' => true],
        ]);

        $email = $this->read('Namen', 'Over acme bv, Lichtjesnacht, Acmee en Zomer.');
        $questions = collect($this->checkPage($this->admin, $this->runOf($email))['questions'])->keyBy('mention');

        $this->assertSame('existing', $questions['acme bv']['answer']);
        $this->assertNull($questions['Lichtjesnacht']['answer']);
        $this->assertTrue($questions['Lichtjesnacht']['open']);
        $this->assertSame(['existing', false], [$questions['Acmee']['answer'], $questions['Acmee']['certain']]);
        $this->assertNull($questions['Zomer']['answer']);

        // Someone has to choose first.
        $this->approveOnPage($this->admin, $this->runOf($email))->assertSessionHasErrors('open');
    }

    public function test_another_organisation_without_a_tie_is_left_out_unless_someone_says_what_it_is_to_us(): void
    {
        $this->tells('Nachtwerk sluit om 5 uur.', [['id' => 'M1', 'text' => 'Nachtwerk', 'type' => '', 'is' => 'outside', 'reason' => 'Een club die nergens voorkomt.']]);
        $email = $this->read('Club', 'Nachtwerk sluit om 5 uur.');
        $run = $this->runOf($email);

        $page = $this->checkPage($this->admin, $run);
        $this->assertTrue($page['questions'][0]['organisation']);
        $this->assertTrue($page['text']['facts'][0]['leftOut']);
        $this->assertSame(0, $page['counts']['in']);

        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'new', 'type_id' => $this->client->id, 'name' => 'Nachtwerk Verhuur B.V.', 'remember' => true])->assertSessionHasNoErrors();

        $page = $this->checkPage($this->admin, $run);
        $this->assertFalse($page['text']['facts'][0]['leftOut']);

        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $entity = Entity::query()->where('name', 'Nachtwerk Verhuur B.V.')->sole();
            $this->assertSame(EntityOrigin::Manual, $entity->origin);
            // Remembered, because that was asked.
            $this->assertTrue($entity->identifiers()->where('normalized_value', 'nachtwerk')->exists());
        });
    }

    public function test_every_answer_counts_at_once_and_can_be_taken_back(): void
    {
        $this->tells('De opbouw start op 18 augustus.', [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K1']]);
        $email = $this->read('Update ML', 'De opbouw start op 18 augustus.');
        $run = $this->runOf($email);
        $id = $this->checkPage($this->admin, $run)['questions'][0]['id'];
        $about = fn (): array => array_column($this->checkPage($this->admin, $run)['text']['facts'][0]['about'], 'name');

        $this->assertSame(['Mysteryland'], $about());

        $this->answer($run, $id, ['answer' => 'existing', 'entity_id' => $this->acme->id])->assertSessionHasNoErrors();
        $this->assertSame(['Acme B.V.'], $about());

        $this->answer($run, $id, ['answer' => 'none'])->assertSessionHasNoErrors();
        $this->assertSame([], $about());

        $this->answer($run, $id, ['answer' => null])->assertSessionHasNoErrors();
        $this->assertSame(['Mysteryland'], $about());

        $this->answer($run, $id, ['answer' => 'existing'])->assertSessionHasErrors('entity_id');
        $this->answer($run, $id, ['answer' => 'new', 'name' => ''])->assertSessionHasErrors(['name', 'type_id']);

        // Nothing is linked to anything by that.
        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityLink::query()->whereNotNull('knowledge_fact_id')->count()));
    }

    public function test_a_different_answer_judges_again_what_depends_on_it(): void
    {
        $rule = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['statement' => 'Acme betaalt binnen 30 dagen.', 'content_hash' => FactWriter::hash('Acme betaalt binnen 30 dagen.')]));
        Tenancy::for($this->account, fn () => app(EntityLinks::class)->link($this->acme, $rule));

        $this->tells('De klant betaalt binnen 60 dagen.', [['id' => 'M1', 'text' => 'AC', 'type' => 'T1', 'is' => 'unknown']]);
        FactConflictChecker::fake(fn (string $prompt): array => ['verdicts' => [['id' => 'N1', 'verdict' => 'contradicts', 'existing_fact_id' => $rule->id, 'explanation' => 'Een andere termijn.', 'holds' => 'new']]])->preventStrayPrompts();

        $email = $this->read('Betalen', 'De klant betaalt binnen 60 dagen.');
        $run = $this->runOf($email);

        $page = $this->checkPage($this->admin, $run);
        $this->assertSame([], $page['conflicts']);

        // Not the choice of someone who says it is Acme, whose known term this contradicts.
        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'existing', 'entity_id' => $this->acme->id])->assertSessionHasNoErrors();

        $page = $this->checkPage($this->admin, $run);
        $this->assertFalse($page['judging']);
        $this->assertSame('Acme betaalt binnen 30 dagen.', $page['conflicts'][0]['known']['statement']);

        // Nobody in particular after all: it contradicts nothing.
        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'none']);
        $page = $this->checkPage($this->admin, $run);
        $this->assertSame([], $page['conflicts']);
        Tenancy::for($this->account, fn () => $this->assertSame(StatementVerdict::New, Statement::query()->sole()->verdict));
    }

    public function test_one_answer_goes_for_the_thread_and_reading_again_keeps_it(): void
    {
        $thread = ['provider_thread_id' => 'draad'];
        $mention = [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K1']];
        $this->tells('De opbouw start op 18 augustus.', $mention);
        $first = $this->read('Update ML', 'De opbouw start op 18 augustus.', $thread);
        $this->tells('De afbouw is op 20 augustus.', $mention);
        $second = $this->read('Re: Update ML', 'De afbouw van ML is op 20 augustus.', $thread);

        $id = $this->checkPage($this->admin, $this->runOf($first))['questions'][0]['id'];
        $this->answer($this->runOf($first), $id, ['answer' => 'existing', 'entity_id' => $this->acme->id]);

        $question = $this->checkPage($this->admin, $this->runOf($second))['questions'][0];
        $this->assertSame(['existing', 'Acme B.V.'], [$question['choice'], $question['entity']['name']]);

        $this->tells('De opbouw start op 18 augustus.', $mention);
        $this->interpret($first);
        $question = $this->checkPage($this->admin, $this->runOf($first))['questions'][0];
        $this->assertSame(['existing', 'Acme B.V.'], [$question['choice'], $question['entity']['name']]);
        $this->assertNotSame($id, $question['id']);
    }

    public function test_what_was_said_not_to_be_one_is_not_asked_again(): void
    {
        $this->tells('Er draait een ML-model.', [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'unknown', 'entity' => 'K1']]);
        $email = $this->read('Model', 'Er draait een ML-model.');
        $run = $this->runOf($email);
        $this->answer($run, $this->checkPage($this->admin, $run)['questions'][0]['id'], ['answer' => 'none']);
        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        $this->tells('Het ML-model is beter.', [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'unknown', 'entity' => 'K1']]);
        $next = $this->read('Model', 'Het ML-model is beter.');

        $this->assertSame([], $this->checkPage($this->admin, $this->runOf($next))['questions']);
    }

    public function test_a_question_is_answered_for_what_it_certainly_names_only(): void
    {
        QuestionAnswerer::fake(fn (): array => ['answered' => false, 'answer' => '', 'sources' => []]);
        $asks = fn (array $mention): array => ['intent' => 'question', 'asks' => true, 'question' => 'Wanneer betaalt Acme?', 'mentions' => [$this->mention($mention)], 'question_about' => ['M1'], 'thread_about' => ['M1']];

        $this->fakeMailAi($asks(['id' => 'M1', 'text' => 'Acme', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true]));
        $sure = $this->read('Vraag', 'Wanneer betaalt Acme?');
        $this->fakeMailAi($asks(['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K1', 'certain' => true]));
        $guess = $this->read('Vraag', 'Wanneer start ML?');

        Tenancy::for($this->account, function () use ($sure, $guess): void {
            $this->assertSame([$this->acme->id], Answer::query()->whereHas('run', fn ($run) => $run->where('email_id', $sure->id))->sole()->entity_ids);
            $this->assertNull(Answer::query()->whereHas('run', fn ($run) => $run->where('email_id', $guess->id))->sole()->entity_ids);
            $this->assertSame([$this->acme->id], $sure->entityLinks()->pluck('entity_id')->all());
            $this->assertSame([], $guess->entityLinks()->pluck('entity_id')->all());
        });
    }

    public function test_whoever_is_on_a_mail_by_domain_is_what_its_thread_is_about_and_a_manual_link_stays(): void
    {
        $this->fakeMailAi(['intent' => 'other', 'mentions' => []]);
        $email = $this->read('Hoi', 'Hallo', ['cc' => [['name' => 'Jan', 'email' => 'jan@acme.nl']]]);

        Tenancy::for($this->account, function () use ($email): void {
            $link = $email->entityLinks()->sole();
            $this->assertSame([$this->acme->id, EntityOrigin::Identifier], [$link->entity_id, $link->origin]);
            app(EntityLinks::class)->link($this->mysteryland, $email, EntityOrigin::Manual, $this->admin);
        });

        $this->interpret($email);

        Tenancy::for($this->account, fn () => $this->assertEqualsCanonicalizing([$this->acme->id, $this->mysteryland->id], $email->entityLinks()->pluck('entity_id')->all()));
    }

    public function test_candidates_are_found_by_name_letters_spelling_and_what_is_known(): void
    {
        Tenancy::for($this->account, function (): void {
            app(EntityLinks::class)->link($this->mysteryland, KnowledgeFact::factory()->create([
                'statement' => 'Rigwerk doet de rigging op 18 augustus.',
                'embedding' => $this->fakeVector('Rigwerk doet de rigging op 18 augustus.', (int) config('knowledge.embeddings.dimensions')),
            ]));
            $this->mysteryland->update(['embedding' => $this->fakeVector('Mysteryland festival', (int) config('knowledge.embeddings.dimensions'))]);
        });
        config(['knowledge.entities.candidate_min_similarity' => 0.3]);

        $this->assertContains('abbreviation', $this->matched('Update ML', 'De opbouw.'));
        // Written small it is just two letters.
        $this->assertSame([], $this->matched('Hoi', 'Dat is 20 ml water.'));
        $this->assertContains('name', $this->matched('Hoi', 'Over mysteryland gesproken.'));
        $this->assertContains('knowledge', $this->matched('', 'Rigwerk doet de rigging op 18 augustus'));
        $this->assertContains('similar', $this->matched('Mysteryland', 'festival'));

        // An alias of a few letters counts only as it is written.
        Tenancy::for($this->account, fn () => app(EntityCatalog::class)->identify($this->mysteryland, EntityIdentifierKind::Alias, 'ML'));
        $this->assertContains('name', $this->matched('Update ML', 'De opbouw.'));
        $this->assertNotContains('name', $this->matched('Hoi', 'Dat is 20 ml water.'));
    }

    public function test_names_are_shortened_by_initials_or_letters_in_order(): void
    {
        $this->assertTrue(EntityNames::shortens('ML', 'Mysteryland'));
        $this->assertTrue(EntityNames::shortens('HL', 'Halte Live B.V.'));
        $this->assertFalse(EntityNames::shortens('XL', 'Mysteryland'));
        $this->assertSame(['sales.acme.nl', 'acme.nl'], EntityNames::domainsOf('Jan@Sales.Acme.nl'));
        $this->assertContains('P-2027-014', EntityNames::codes('Zie P-2027-014.'));
    }

    public function test_another_accounts_mentions_are_out_of_reach(): void
    {
        $this->tells('De opbouw start.', [['id' => 'M1', 'text' => 'ML', 'type' => 'T2', 'is' => 'existing', 'entity' => 'K1']]);
        $email = $this->read('Update ML', 'De opbouw start.');
        $run = $this->runOf($email);
        $page = $this->checkPage($this->admin, $run);

        $theirs = Account::factory()->create();
        $stranger = User::factory()->withAccount($theirs)->create();
        $theirEntity = Tenancy::for($theirs, fn () => Entity::factory()->create());

        // Theirs cannot be chosen here.
        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'existing', 'entity_id' => $theirEntity->id])->assertSessionHasErrors('entity_id');

        $this->actingAs($stranger)
            ->patch(route('knowledge.contributions.answer', [$run, $page['questions'][0]['id']]), ['seen' => $page['seen'], 'answer' => 'none'])
            ->assertNotFound();

        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();
        $this->actingAs($member)
            ->patch(route('knowledge.contributions.answer', [$run, $page['questions'][0]['id']]), ['seen' => $page['seen'], 'answer' => 'none'])
            ->assertForbidden();

        // A mention of another contribution is not answered from this one.
        $this->tells('Iets over Acme.', [['id' => 'M1', 'text' => 'Acme', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1']]);
        $other = $this->read('Acme', 'Iets over Acme.');
        $otherId = $this->checkPage($this->admin, $this->runOf($other))['questions'][0]['id'];
        $this->answer($run, $otherId, ['answer' => 'none'])->assertSessionHasErrors('choices');

        Tenancy::for($this->account, fn () => $this->assertSame(0, EntityMention::query()->whereNotNull('resolution')->count()));
    }

    /**
     * @param  list<array<string, mixed>>  $mentions
     */
    private function tells(string $statement, array $mentions): void
    {
        $this->fakeMailAi([
            'intent' => 'information',
            'asks' => false,
            'tells' => true,
            'statements' => [[
                'statement' => $statement, 'subject' => 'afspraak', 'valid_from' => null, 'flag' => '', 'corrects' => '', 'from_history' => false,
                'about' => array_column($mentions, 'id'),
            ]],
            'mentions' => array_map($this->mention(...), $mentions),
            'question_about' => [],
            'thread_about' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $mention
     * @return array<string, mixed>
     */
    private function mention(array $mention): array
    {
        return ['sentence' => '', 'type' => '', 'entity' => '', 'certain' => false, 'alternatives' => [], 'new_name' => '', 'aliases' => [], 'reason' => '', ...$mention];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function read(string $subject, string $text, array $attributes = []): Email
    {
        $email = Tenancy::for($this->account, fn () => Email::factory()->create([
            'mailbox_id' => $this->mailbox->id,
            'subject' => $subject,
            'body_text' => $text,
            'content_text' => $text,
            'from_email' => 'sanne@licht.nl',
            'to' => [['name' => null, 'email' => 'kennis@licht.nl']],
            ...$attributes,
        ]));

        $this->interpret($email);

        return $email;
    }

    private function interpret(Email $email): Run
    {
        return Tenancy::for($this->account, fn () => app(EmailInterpreter::class)->interpret($email->refresh(), InterpretationMode::Addressed, SenderAccess::LearnAndAnswer, RunTrigger::Mail))
            ?? $this->fail('It was not read.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function answer(Run $run, int $mentionId, array $data): TestResponse
    {
        return $this->actingAs($this->admin)->patch(route('knowledge.contributions.answer', [$run, $mentionId]), [
            'seen' => $this->checkPage($this->admin, $run)['seen'],
            ...$data,
        ]);
    }

    /**
     * How Mysteryland was found in a mail.
     *
     * @return list<string>
     */
    private function matched(string $subject, string $text): array
    {
        return Tenancy::for($this->account, function () use ($subject, $text): array {
            $email = Email::factory()->create(['mailbox_id' => $this->mailbox->id, 'subject' => $subject, 'content_text' => $text, 'body_text' => $text]);
            $found = app(EntityCandidates::class)->forMail($email, $subject."\n".$text);

            return collect($found)->first(fn (EntityCandidate $candidate): bool => $candidate->entity->id === $this->mysteryland->id)->matched ?? [];
        });
    }
}
