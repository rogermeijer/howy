<?php

namespace Tests\Feature\Knowledge;

use App\Enums\ProcessingStatus;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\User;
use App\Services\Knowledge\DocumentUploader;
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
        ])));

        Tenancy::for($account, function () use ($directory): void {
            app(KnowledgeSnapshot::class)->import("{$directory}/oud.json.gz", 'knowledge');

            $versions = DocumentVersion::query()->orderBy('version_number')->get();
            $this->assertSame([ProcessingStatus::Ready, ProcessingStatus::Rejected, ProcessingStatus::Review], $versions->map(fn (DocumentVersion $version) => $version->displayStatus())->all());
            $this->assertSame('Waarom.', $versions[1]->rejection_reason);
            $this->assertTrue($versions[2]->awaitsApproval());
            $this->assertSame(1, $versions[0]->currentRun?->steps->count());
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
