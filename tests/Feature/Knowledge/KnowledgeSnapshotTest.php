<?php

namespace Tests\Feature\Knowledge;

use App\Enums\ProcessingStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EntityExternalRef;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Knowledge\DocumentUploader;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\SearchQuery;
use App\Services\Knowledge\Seeding\KnowledgeSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ApprovesDocuments;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * A processed knowledge base survives export and import into a fresh account
 * unchanged, without any AI call on the way back.
 */
class KnowledgeSnapshotTest extends TestCase
{
    use ApprovesDocuments, FakesKnowledgeAi, RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/cc-snapshot-'.uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_processed_knowledge_base_round_trips_through_a_snapshot(): void
    {
        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();
        Process::fake([
            '*pdfinfo*' => Process::result("Pages: 2\n"),
            '*pdftohtml*' => Process::result((string) file_get_contents(base_path('tests/Fixtures/Knowledge/personeelshandboek.pdf.xml'))),
        ]);

        $source = Account::factory()->create(['name' => 'Bron']);
        $before = Tenancy::for($source, function () use ($source) {
            $user = User::factory()->withAccount($source)->create();
            app(DocumentUploader::class)->create(UploadedFile::fake()->createWithContent('handboek.pdf', '%PDF-1.4 snapshot'), ['type' => 'handbook', 'is_core' => true, 'language' => 'nl'], $user);
            $this->approvePending($source, $user);

            app(KnowledgeSnapshot::class)->export($this->directory, 'bron', 'Bron');

            return $this->fingerprint();
        });

        $this->assertFileExists("{$this->directory}/bron.json.gz");
        $this->assertGreaterThan(0, $before['facts']);
        $this->assertGreaterThan(0, $before['topics']);

        // A different account, a fresh start: no AI may be called.
        config(['ai.providers.openai.key' => null]);
        $target = Account::factory()->create(['name' => 'Doel']);

        Tenancy::for($target, function () use ($before) {
            app(KnowledgeSnapshot::class)->import("{$this->directory}/bron.json.gz", 'knowledge');

            $this->assertSame($before, $this->fingerprint());
            $this->assertSame('De kennisbank van Noordkade, een installatiebedrijf.', KnowledgeProfile::query()->sole()->text);

            // Folder paths were rebuilt from the new ids.
            foreach (KnowledgeTopic::query()->whereNotNull('parent_id')->with('parent')->get() as $topic) {
                $this->assertStringStartsWith($topic->parent?->path.'.', $topic->path);
            }

            $document = Document::query()->with('currentVersion')->sole();
            $this->assertNotNull($document->currentVersion);
            $this->assertSame(ProcessingStatus::Ready, $document->status());
            $this->assertGreaterThan(5, $document->currentVersion->currentRun?->steps->count());
            Storage::disk('knowledge')->assertExists($document->currentVersion->path);
            Storage::disk('knowledge')->assertExists((string) $document->currentVersion->extracted_path);

            $result = app(KnowledgeSearch::class)->search(new SearchQuery('ziekmelding WhatsApp'));
            $this->assertNotEmpty($result->passages);
            $this->assertSame($document->id, $result->passages[0]->documentId);
        });

        // The source account is untouched.
        Tenancy::for($source, fn () => $this->assertSame($before, $this->fingerprint()));
    }

    public function test_what_the_knowledge_is_about_comes_along(): void
    {
        $source = Account::factory()->create();

        Tenancy::for($source, function (): void {
            $catalog = app(EntityCatalog::class);
            $client = $catalog->create(EntityType::factory()->create(['name' => 'Klant']), 'Halte Live', aliases: ['HL']);
            $project = $catalog->create(EntityType::factory()->create(['name' => 'Project']), 'Zomer');
            $type = EntityRelationType::factory()->create(['name' => 'project van', 'from_entity_type_id' => $project->entity_type_id, 'to_entity_type_id' => $client->entity_type_id]);
            EntityRelation::create(['entity_relation_type_id' => $type->id, 'from_entity_id' => $project->id, 'to_entity_id' => $client->id, 'origin' => 'manual']);
            EntityExternalRef::create(['entity_id' => $client->id, 'provider' => 'crm', 'external_id' => '42']);

            $links = app(EntityLinks::class);
            $links->link($client, KnowledgeTopic::factory()->create(['name' => 'Producties']));
            $links->link($client, Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]));

            app(KnowledgeSnapshot::class)->export($this->directory, 'bron', 'Bron');
        });

        Tenancy::for(Account::factory()->create(), function (): void {
            app(KnowledgeSnapshot::class)->import("{$this->directory}/bron.json.gz", 'knowledge');

            $relation = EntityRelation::query()->with(['type', 'from.type', 'to.identifiers', 'to.externalRefs'])->sole();
            $this->assertSame(['Zomer', 'Project', 'project van', 'Halte Live'], [$relation->from->name, $relation->from->type->name, $relation->type->name, $relation->to->name]);
            $this->assertSame(['Halte Live', 'HL'], $relation->to->identifiers->sortBy('id')->pluck('value')->values()->all());
            $this->assertSame('42', $relation->to->externalRefs->sole()->external_id);

            // Mail stays behind, so what it was about does too.
            $link = EntityLink::query()->with('topic')->sole();
            $this->assertSame('Producties', $link->topic?->name);
            $this->assertSame($relation->to_entity_id, $link->entity_id);
        });
    }

    public function test_a_snapshot_from_before_runs_still_imports(): void
    {
        Storage::fake('knowledge');
        $account = Account::factory()->create();
        $directory = $this->directory;
        File::ensureDirectoryExists("{$directory}/files");

        $row = fn (int $id, string $status, ?string $approved): array => [
            'id' => $id, 'document_id' => 1, 'version_number' => $id, 'original_filename' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1,
            'sha256' => str_repeat((string) $id, 64), 'status' => $status, 'error' => $status === 'rejected' ? 'Waarom.' : null, 'approved_at' => $approved,
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00', 'processed_at' => '2026-11-01 10:00:00', 'file' => "{$id}.pdf", 'extracted' => null, 'uploaded_by' => null,
        ];

        foreach ([1, 2, 3] as $id) {
            file_put_contents("{$directory}/files/{$id}.pdf", 'x');
        }

        file_put_contents("{$directory}/oud.json.gz", (string) gzencode((string) json_encode([
            'format' => 1,
            'documents' => [['id' => 1, 'title' => 'Handboek', 'type' => 'handbook', 'is_core' => true, 'language' => 'nl', 'current_version_id' => 1, 'uploaded_by' => null]],
            'versions' => [$row(1, 'ready', '2026-11-01 10:00:00'), $row(2, 'rejected', null), $row(3, 'review', null)],
            'steps' => [['id' => 1, 'document_version_id' => 1, 'step' => 'extract', 'status' => 'succeeded', 'attempts' => 1, 'meta' => '{}']],
            // Folders had a kind once.
            'topics' => [['id' => 1, 'parent_id' => null, 'depth' => 1, 'path' => '1', 'kind' => 'project', 'name' => 'Personeel', 'slug' => 'personeel', 'origin' => 'ai', 'review_status' => 'approved']],
        ])));

        Tenancy::for($account, function () use ($directory): void {
            app(KnowledgeSnapshot::class)->import("{$directory}/oud.json.gz", 'knowledge');

            $versions = DocumentVersion::query()->orderBy('version_number')->get();
            $this->assertSame([ProcessingStatus::Ready, ProcessingStatus::Rejected, ProcessingStatus::Review], $versions->map(fn (DocumentVersion $version) => $version->displayStatus())->all());
            $this->assertSame('Waarom.', $versions[1]->rejection_reason);
            $this->assertTrue($versions[2]->awaitsApproval());
            $this->assertSame(1, $versions[0]->currentRun?->steps->count());
            $this->assertSame('Personeel', KnowledgeTopic::query()->sole()->name);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function fingerprint(): array
    {
        return [
            'sections' => DocumentSection::query()->count(),
            'chunks' => KnowledgeChunk::query()->orderBy('content_hash')->get()->map(fn (KnowledgeChunk $chunk) => [$chunk->content_hash, $chunk->context, $chunk->getRawOriginal('embedding'), $chunk->is_current])->all(),
            'facts' => KnowledgeFact::query()->orderBy('content_hash')->get()->map(fn (KnowledgeFact $fact) => [$fact->statement, $fact->status->value, $fact->section?->heading_path])->all(),
            'topics' => KnowledgeTopic::query()->with('parent')->get()->map(fn (KnowledgeTopic $topic) => ($topic->parent->name ?? '').'>'.$topic->name.'@'.$topic->depth)->sort()->values()->all(),
            'links' => KnowledgeTopicLink::query()->with(['topic', 'linkable'])->get()->map(fn (KnowledgeTopicLink $link) => $link->topic->name.'='.($link->linkable instanceof DocumentSection ? $link->linkable->heading_path : '?'))->sort()->values()->all(),
        ];
    }
}
