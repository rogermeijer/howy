<?php

namespace Tests\Feature\Knowledge;

use App\Enums\EntityOrigin;
use App\Enums\FactStatus;
use App\Enums\InterpretationMode;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\SenderAccess;
use App\Enums\SourceKind;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Models\Document;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\DocumentFitJudge;
use App\Services\Knowledge\Ai\Agents\EntityLinker;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\Agents\SectionEnricher;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Mail\Interpretation\EmailInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Prompts\AgentPrompt;
use RuntimeException;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesGmailSending;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * What a document and its facts are about is filled in on the check page,
 * before they are held against anything.
 */
class DocumentEntityLinkingTest extends TestCase
{
    use ChecksContributions, FakesGmailSending, FakesKnowledgeAi, RefreshDatabase;

    private const string SICK = 'Ziekmelden gebeurt vóór 08:00 uur telefonisch.';

    private const string LEAVE = 'Er zijn 30 vakantiedagen per jaar.';

    private Account $account;

    private User $admin;

    private EntityType $client;

    private Entity $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result((string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'))),
        ]);
        $this->fakeGmailSend();
        $this->fakeKnowledgeAi();
        $this->fakeMailAi();
        config(['knowledge.review.min_similarity' => 0.05]);

        SectionEnricher::fake(function (string $prompt): array {
            preg_match('/Section: ([^\n]+)/', $prompt, $section);
            $statement = match (trim((string) last(explode(' › ', $section[1] ?? '')))) {
                '2.1 Vakantiedagen' => self::LEAVE,
                '3 Ziekmelding' => self::SICK,
                default => null,
            };

            return ['summary' => 'Samenvatting.', 'facts' => $statement === null ? [] : [['statement' => $statement, 'subject' => 'x', 'valid_from' => null, 'confidence' => 0.9]]];
        })->preventStrayPrompts();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->account->forceFill(['entity_awareness' => true])->save();
        $this->admin = User::factory()->withAccount($this->account)->create();

        Tenancy::for($this->account, function (): void {
            $this->client = EntityType::factory()->create(['name' => 'Klant']);
            $this->acme = app(EntityCatalog::class)->create($this->client, 'Acme B.V.');
        });
    }

    public function test_switched_off_it_is_never_asked(): void
    {
        $this->account->forceFill(['entity_awareness' => false])->save();
        $this->upload();

        EntityLinker::assertNeverPrompted();
        Tenancy::for($this->account, fn () => $this->assertFalse($this->version()->currentRun?->steps->contains('step', RunStepType::Entities)));
    }

    public function test_it_is_asked_once_and_its_facts_follow_the_document(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Acme B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true])], ['M1']);

        $page = $this->checkPage($this->admin, $this->runOf($this->upload('Contract Acme B.V.')));

        // Not a line of the request, or of the answer, per fact.
        EntityLinker::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, self::SICK) && str_contains($prompt->prompt, '- [S0] '));
        $this->assertSame(1, Tenancy::for($this->account, fn () => AiUsageRecord::query()->where('step', 'entity_link')->count()));

        $rows = collect($page['documents'][0]['groups'])->flatMap(fn (array $group): array => $group['facts']);
        $this->assertSame(['Acme B.V.', 'Acme B.V.'], $rows->map(fn (array $row): ?string => $row['about'][0]['name'] ?? null)->all());
    }

    public function test_a_section_about_someone_else_takes_its_facts_along(): void
    {
        Tenancy::for($this->account, fn () => app(EntityCatalog::class)->create($this->client, 'Nachtwerk B.V.'));

        $mentions = [
            $this->mention(['id' => 'M1', 'text' => 'Acme B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true]),
            $this->mention(['id' => 'M2', 'text' => 'Nachtwerk B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K2', 'certain' => true]),
        ];
        EntityLinker::fake(function (string $prompt) use ($mentions): array {
            preg_match('/- \[(S\d+)\] [^\n]*3 Ziekmelding/', $prompt, $sick);
            preg_match('/- \[(S\d+)\] [^\n]*2\.1 Vakantiedagen/', $prompt, $leave);

            return ['mentions' => $mentions, 'document_about' => ['M1'], 'sections' => [
                ['id' => $sick[1], 'about' => ['M2']],
                // How we ourselves always work.
                ['id' => $leave[1], 'about' => []],
                ['id' => 'S999', 'about' => ['M2']],
            ]];
        })->preventStrayPrompts();

        $page = $this->checkPage($this->admin, $this->runOf($this->upload('Contract Acme B.V. en Nachtwerk B.V.')));

        $about = collect($page['documents'][0]['groups'])->flatMap(fn (array $group): array => $group['facts'])
            ->mapWithKeys(fn (array $row): array => [$row['statement'] => array_column($row['about'], 'name')]);

        $this->assertSame(['Acme B.V.'], array_column($page['documents'][0]['about'], 'name'));
        $this->assertSame(['Nachtwerk B.V.'], $about[self::SICK]);
        $this->assertSame([], $about[self::LEAVE]);
    }

    public function test_published_and_processed_again_with_nothing_changed_it_is_not_asked_again(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Acme B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true])], ['M1']);
        $document = $this->upload('Contract Acme B.V.');
        $this->approveOnPage($this->admin, $this->runOf($document))->assertSessionHasNoErrors();

        $asked = fn (): int => Tenancy::for($this->account, fn () => AiUsageRecord::query()->where('step', 'entity_link')->count());
        $links = fn (): array => Tenancy::for($this->account, fn () => EntityLink::query()->orderBy('id')->pluck('id')->all());

        // The first time as a published version it is looked at; after that it stands.
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();
        $this->assertSame(2, $asked());
        $before = $links();

        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();
        $this->assertSame(2, $asked());
        $this->assertSame($before, $links());
        Tenancy::for($this->account, fn () => $this->assertArrayHasKey('reason', $this->version()->currentRun->steps->firstWhere('step', RunStepType::Entities)->meta));

        // Someone new it could be about: asked again.
        Tenancy::for($this->account, fn () => app(EntityCatalog::class)->create($this->client, 'Contract B.V.'));
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();
        $this->assertSame(3, $asked());
    }

    public function test_what_its_facts_are_about_decides_what_they_are_held_against(): void
    {
        $rule = $this->known('Ziekmelden gebeurt vóór 09:00 uur telefonisch.');
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Acme B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true])], ['M1'], ['M1']);
        FactConflictChecker::fake(fn (string $prompt): array => ['verdicts' => array_map(
            fn (string $id): array => ['id' => $id, 'verdict' => 'contradicts', 'existing_fact_id' => $rule->id, 'explanation' => 'Een ander tijdstip.', 'holds' => 'new'],
            preg_match_all('/<statement id="(N\d+)"/', $prompt, $ids) ? $ids[1] : [],
        )])->preventStrayPrompts();

        $document = $this->upload('Contract Acme B.V.');
        $page = $this->checkPage($this->admin, $this->runOf($document));

        $this->assertSame([], $page['conflicts']);
        $this->assertSame('Acme B.V.', $page['questions'][0]['entity']['name']);
        $this->assertTrue($page['questions'][0]['certain']);
        $this->assertSame('Acme B.V.', $page['documents'][0]['about'][0]['name']);
        $rows = collect($page['documents'][0]['groups'])->flatMap(fn (array $group): array => $group['facts']);
        $this->assertSame(['Acme B.V.', 'Acme B.V.'], $rows->map(fn (array $row): ?string => $row['about'][0]['name'] ?? null)->all());
        $this->assertNotNull($rows->firstWhere('statement', self::SICK)['exception']);

        $this->approveOnPage($this->admin, $this->runOf($document))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($rule): void {
            $this->assertSame(FactStatus::Core, $rule->refresh()->status);
            // Its facts, and the published version.
            $this->assertSame(2, EntityLink::query()->whereNotNull('knowledge_fact_id')->where('entity_id', $this->acme->id)->count());
            $this->assertSame(1, EntityLink::query()->where('document_version_id', $this->version()->id)->count());
            $this->assertSame(0, EntityMentionTarget::query()->count());
        });
    }

    public function test_an_unknown_organisation_is_one_question_with_whether_it_belongs(): void
    {
        Tenancy::for($this->account, fn () => KnowledgeProfile::query()->create(['text' => 'Wij zijn Licht.', 'origin' => 'ai']));
        DocumentFitJudge::fake(fn (): array => ['verdict' => 'misfit', 'reason' => 'Van Nachtwerk.', 'unfitting_section_ids' => []]);
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Nachtwerk B.V.', 'is' => 'outside', 'reason' => 'Geen band te zien.'])], ['M1'], ['M1']);

        $document = $this->upload();
        $run = $this->runOf($document);
        $page = $this->checkPage($this->admin, $run);

        $this->assertTrue($page['questions'][0]['organisation']);
        $this->assertNull($page['documents'][0]['misfit']);
        $this->assertTrue($page['documents'][0]['leftOut']);

        // A client after all: then it belongs, and so does all of it.
        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'new', 'type_id' => $this->client->id, 'name' => 'Nachtwerk B.V.'])->assertSessionHasNoErrors();
        $page = $this->checkPage($this->admin, $run);
        $this->assertFalse($page['documents'][0]['leftOut']);
        $this->assertSame(2, $page['counts']['in']);

        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();
        Tenancy::for($this->account, function (): void {
            $entity = Entity::query()->where('name', 'Nachtwerk B.V.')->sole();
            $this->assertSame(3, $entity->links()->count());
        });
    }

    public function test_a_role_is_not_asked_about_in_a_document_that_names_whose_it_is(): void
    {
        $this->says([
            $this->mention(['id' => 'M1', 'text' => 'Digital Event Support BV', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Digital Event Support BV']),
            $this->mention(['id' => 'M2', 'text' => 'Controller', 'role' => true, 'type' => 'T1', 'is' => 'unknown']),
        ], ['M1', 'M2'], ['M2']);

        $page = $this->checkPage($this->admin, $this->runOf($this->upload('DPA')));

        $this->assertSame(['Digital Event Support BV'], array_column($page['questions'], 'mention'));
        $this->assertSame(0, $page['counts']['openQuestions']);
        $this->assertSame(['Digital Event Support BV'], array_column($page['documents'][0]['about'], 'name'));

        // What is said of the role is not company-wide.
        $rows = collect($page['documents'][0]['groups'])->flatMap(fn (array $group): array => $group['facts']);
        $this->assertSame(['Digital Event Support BV', 'Digital Event Support BV'], $rows->map(fn (array $row): ?string => $row['about'][0]['name'] ?? null)->all());
    }

    public function test_a_role_is_called_after_who_has_it(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Opdrachtgever', 'role' => true, 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true])], ['M1'], ['M1']);

        $page = $this->checkPage($this->admin, $this->runOf($this->upload('Contract Acme B.V.')));

        $this->assertSame(['Acme B.V.'], array_column($page['questions'], 'mention'));
    }

    public function test_a_role_in_a_document_that_names_nobody_is_asked_every_time(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Controller', 'role' => true, 'type' => 'T1', 'is' => 'unknown'])], ['M1'], ['M1']);

        $run = $this->runOf($this->upload('DPA'));
        $page = $this->checkPage($this->admin, $run);
        $this->assertSame(['Controller'], array_column($page['questions'], 'mention'));
        $this->assertNull($page['questions'][0]['suggestion']);

        $this->answer($run, $page['questions'][0]['id'], ['answer' => 'existing', 'entity_id' => $this->acme->id])->assertSessionHasNoErrors();
        $this->approveOnPage($this->admin, $run)->assertSessionHasNoErrors();

        // Who it was in this one says nothing about the next.
        $next = $this->checkPage($this->admin, $this->runOf($this->upload('Andere DPA')));
        $this->assertNull(collect($next['questions'])->firstWhere('mention', 'Controller')['suggestion'] ?? null);
        $this->assertContains('Controller', array_column($next['questions'], 'mention'));
    }

    public function test_one_left_out_creates_nothing(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Nachtwerk B.V.', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Nachtwerk B.V.'])], ['M1'], ['M1']);
        $document = $this->upload();
        $run = $this->runOf($document);

        $this->chooseOnPage($this->admin, $run, ["d{$this->version()->id}" => 'omit']);
        $this->approveOnPage($this->admin, $run, ['confirmed' => true])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $this->assertSame(1, Entity::query()->count());
            // Stripped with its facts.
            $this->assertSame(0, EntityMentionTarget::query()->whereNotNull('knowledge_fact_id')->count());
        });
    }

    public function test_a_tie_is_told_to_whoever_judges_whether_it_belongs(): void
    {
        Tenancy::for($this->account, fn () => KnowledgeProfile::query()->create(['text' => 'Wij zijn Licht.', 'origin' => 'ai']));
        DocumentFitJudge::fake(fn (): array => ['verdict' => 'fits', 'reason' => '', 'unfitting_section_ids' => []]);
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Nachtwerk', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Nachtwerk B.V.', 'reason' => 'De mail noemt ze onze klant.'])], ['M1'], []);

        $this->upload();

        DocumentFitJudge::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '<tie name="Nachtwerk B.V." is="Klant (new)">De mail noemt ze onze klant.</tie>'));
    }

    public function test_what_was_written_along_with_it_is_context_without_addresses(): void
    {
        $this->says([], [], []);
        $document = $this->upload();
        $email = $this->mailOf($this->version(), 'Dit is de DPA van onze klant, vragen aan jan@acme.nl.');
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();

        EntityLinker::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<mail subject=\"{$email->subject}\">\nDit is de DPA van onze klant, vragen aan [email]."));
    }

    public function test_reading_its_mail_again_looks_at_it_again(): void
    {
        $this->says([$this->mention(['id' => 'M1', 'text' => 'Nachtwerk', 'is' => 'outside'])], ['M1'], ['M1']);
        $document = $this->upload();
        $email = $this->mailOf($this->version(), 'Dit is de DPA van onze klant.');
        Tenancy::for($this->account, function () use ($email): void {
            $read = Run::factory()->reading($email)->done()->create();
            $this->version()->currentRun()->sole()->update(['parent_id' => $read->id, 'root_id' => $read->id, 'trigger' => RunTrigger::Attachment]);
        });
        $run = $this->runOf($email);
        $this->assertSame('outside', $this->checkPage($this->admin, $run)['questions'][0]['answer']);

        $this->says([$this->mention(['id' => 'M1', 'text' => 'Nachtwerk', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Nachtwerk B.V.'])], ['M1'], ['M1']);
        $this->fakeMailAi(['intent' => 'information', 'asks' => false, 'tells' => true, 'mentions' => [], 'question_about' => [], 'thread_about' => []]);
        Tenancy::for($this->account, fn () => app(EmailInterpreter::class)->interpret($email->refresh(), InterpretationMode::Addressed, SenderAccess::LearnAndAnswer, RunTrigger::Manual));

        $again = $this->runOf($email);
        $this->assertNotSame($run->id, $again->id);
        $page = $this->checkPage($this->admin, $again);
        $this->assertCount(1, $page['questions']);
        $this->assertSame(['new', 'Nachtwerk B.V.'], [$page['questions'][0]['answer'], $page['questions'][0]['newName']]);
        $this->assertFalse($page['documents'][0]['leftOut']);

        $this->approveOnPage($this->admin, $again)->assertSessionHasNoErrors();
        Tenancy::for($this->account, fn () => $this->assertSame(1, Entity::query()->where('name', 'Nachtwerk B.V.')->count()));
    }

    public function test_a_persons_answer_stays_when_it_is_looked_at_again(): void
    {
        $says = [$this->mention(['id' => 'M1', 'text' => 'Nachtwerk', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Nachtwerk B.V.'])];
        $this->says($says, ['M1'], ['M1']);
        $document = $this->upload();
        $run = $this->runOf($document);
        $this->answer($run, $this->checkPage($this->admin, $run)['questions'][0]['id'], ['answer' => 'existing', 'entity_id' => $this->acme->id]);

        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();

        $question = $this->checkPage($this->admin, $this->runOf($document))['questions'][0];
        $this->assertSame(['existing', 'Acme B.V.'], [$question['choice'], $question['entity']['name']]);
    }

    public function test_one_that_is_published_gets_only_what_is_sure(): void
    {
        $this->says([], [], []);
        $document = $this->upload('Acme B.V.');
        $this->approveOnPage($this->admin, $this->runOf($document))->assertSessionHasNoErrors();

        $this->says([
            $this->mention(['id' => 'M1', 'text' => 'Acme B.V.', 'type' => 'T1', 'is' => 'existing', 'entity' => 'K1', 'certain' => true]),
            $this->mention(['id' => 'M2', 'text' => 'Nachtwerk', 'type' => 'T1', 'is' => 'new', 'new_name' => 'Nachtwerk B.V.']),
        ], ['M1', 'M2'], ['M1', 'M2']);
        $this->actingAs($this->admin)->post(route('knowledge.documents.reprocess', $document))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function (): void {
            $this->assertSame(1, Entity::query()->count());
            $this->assertSame(0, EntityMention::query()->count());
            $this->assertSame([EntityOrigin::Ai], EntityLink::query()->get()->pluck('origin')->unique()->values()->all());
            $this->assertSame(1, EntityLink::query()->where('document_version_id', $this->version()->id)->count());
        });
    }

    public function test_one_that_fails_leaves_the_document_reviewable(): void
    {
        EntityLinker::fake(fn () => throw new RuntimeException('HTTP request returned status code 500'));
        $document = $this->upload();

        $page = $this->checkPage($this->admin, $this->runOf($document));
        $this->assertSame([], $page['questions']);
        $this->assertSame(2, $page['counts']['in']);
    }

    private function upload(string $title = 'Handboek'): Document
    {
        $this->actingAs($this->admin)->post(route('knowledge.documents.store'), [
            'file' => UploadedFile::fake()->createWithContent($title.'.pdf', '%PDF-1.4 '.$title),
            'type' => 'other',
            'is_core' => true,
            'language' => 'nl',
        ])->assertSessionHasNoErrors();

        return Tenancy::for($this->account, fn () => Document::query()->latest('id')->firstOrFail());
    }

    private function version(): DocumentVersion
    {
        return Tenancy::for($this->account, fn () => DocumentVersion::query()->latest('id')->firstOrFail());
    }

    private function known(string $statement): KnowledgeFact
    {
        return Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create([
            'statement' => $statement,
            'content_hash' => FactWriter::hash($statement),
            'embedding' => $this->fakeVector($statement, (int) config('knowledge.embeddings.dimensions')),
        ]));
    }

    private function mailOf(DocumentVersion $version, string $text): Email
    {
        return Tenancy::for($this->account, function () use ($version, $text): Email {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'subject' => 'DPA', 'content_text' => $text, 'body_text' => $text]);
            DocumentSource::create(['document_version_id' => $version->id, 'document_id' => $version->document_id, 'kind' => SourceKind::Mail, 'email_id' => $email->id, 'filename' => $version->original_filename]);

            return $email;
        });
    }

    /**
     * What the model says of the document, and of its sections when those
     * are about something else: its facts follow.
     *
     * @param  list<array<string, mixed>>  $mentions
     * @param  list<string>  $document
     * @param  list<string>|null  $facts
     */
    private function says(array $mentions, array $document, ?array $facts = null): void
    {
        EntityLinker::fake(function (string $prompt) use ($mentions, $document, $facts): array {
            preg_match_all('/^- \[(S\d+)\]/m', $prompt, $ids);

            // Facts follow their section: about something else than the document, every section is.
            return ['mentions' => $mentions, 'document_about' => $document, 'sections' => $facts === null || $facts === $document
                ? []
                : array_map(fn (string $id): array => ['id' => $id, 'about' => $facts], $ids[1])];
        })->preventStrayPrompts();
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
     * @param  array<string, mixed>  $data
     */
    private function answer(Run $run, int $mentionId, array $data): TestResponse
    {
        return $this->actingAs($this->admin)->patch(route('knowledge.contributions.answer', [$run, $mentionId]), [
            'seen' => $this->checkPage($this->admin, $run)['seen'],
            ...$data,
        ]);
    }
}
