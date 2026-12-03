<?php

namespace App\Services\Knowledge\Seeding;

use App\Facades\Tenancy;
use App\Models\AiUsageRecord;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Entity;
use App\Models\EntityExternalRef;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * A processed knowledge base as a file: everything the AI produced (sections,
 * chunks with context lines and embeddings, summaries, facts, folders) plus
 * the originals, so a fresh database can have it back without a single AI
 * call. Ids are remapped on import; vectors travel as packed float32.
 *
 * Works on the current account: call inside Tenancy::for().
 */
class KnowledgeSnapshot
{
    public const int FORMAT = 2;

    /** @var array<string, array<string, int>> per table, what it has */
    private array $columns = [];

    /**
     * Write the current account's knowledge base to $directory/$file.json.gz,
     * labelled with the account's name so a seeder can find it again.
     *
     * @return array<string, int> counts per kind
     */
    public function export(string $directory, string $file, string $account): array
    {
        $files = $directory.'/files';
        @mkdir($files, 0755, true);

        $emails = User::query()->pluck('email', 'id');

        $versions = DocumentVersion::query()->orderBy('id')->get()->map(function (DocumentVersion $version) use ($files, $emails): array {
            $extension = pathinfo($version->path, PATHINFO_EXTENSION);
            $disk = Storage::disk($version->disk);

            file_put_contents("{$files}/{$version->sha256}.{$extension}", $disk->get($version->path));

            if ($version->extracted_path !== null && $disk->exists($version->extracted_path)) {
                file_put_contents("{$files}/{$version->sha256}.extracted.json", $disk->get($version->extracted_path));
            }

            return [
                ...$this->raw($version, ['account_id', 'disk', 'path', 'extracted_path', 'uploaded_by_user_id', 'approved_by_user_id']),
                'uploaded_by' => $emails[$version->uploaded_by_user_id] ?? null,
                'file' => "{$version->sha256}.{$extension}",
                'extracted' => $version->extracted_path === null ? null : "{$version->sha256}.extracted.json",
            ];
        })->all();

        $data = [
            'format' => self::FORMAT,
            'account' => $account,
            'embedding_model' => config('knowledge.embeddings.model'),
            'dimensions' => (int) config('knowledge.embeddings.dimensions'),
            'documents' => Document::query()->orderBy('id')->get()->map(fn (Document $document): array => [
                // Who set it aside stays behind; that it is ignored goes along.
                ...$this->raw($document, ['account_id', 'uploaded_by_user_id', 'ignored_by_user_id']),
                'uploaded_by' => $emails[$document->uploaded_by_user_id] ?? null,
            ])->all(),
            'versions' => $versions,
            // How each version was processed; which mail or person set it off stays behind.
            'runs' => array_map(
                fn (array $row): array => [...array_diff_key($row, array_flip(['parent_id', 'root_id', 'email_id', 'triggered_by_user_id']))],
                $this->rows(Run::query()->whereNotNull('document_version_id')->orderBy('id')->get()),
            ),
            'steps' => array_map(
                fn (array $row): array => array_diff_key($row, array_flip(['resolved_by_user_id'])),
                $this->rows(RunStep::query()->whereHas('run', fn ($query) => $query->whereNotNull('document_version_id'))->orderBy('id')->get()),
            ),
            'sections' => $this->rows(DocumentSection::query()->orderBy('id')->get()),
            'chunks' => $this->rows(KnowledgeChunk::query()->orderBy('id')->get(), vectors: true),
            'summaries' => $this->rows(KnowledgeSummary::query()->orderBy('id')->get()),
            'facts' => array_map(
                fn (array $row): array => array_diff_key($row, ['ignored_by_user_id' => true]),
                $this->rows(KnowledgeFact::query()->orderBy('id')->get(), vectors: true),
            ),
            'topics' => $this->rows(KnowledgeTopic::query()->orderBy('depth')->orderBy('id')->get(), vectors: true),
            'links' => $this->rows(KnowledgeTopicLink::query()->orderBy('id')->get()),
            // Who wrote it stays behind.
            'profiles' => array_map(
                fn (array $row): array => array_diff_key($row, ['edited_by_user_id' => true]),
                $this->rows(KnowledgeProfile::query()->get()),
            ),
            'usage' => $this->rows(AiUsageRecord::query()->orderBy('id')->get()),
            'entity_types' => $this->rows(EntityType::query()->orderBy('id')->get()),
            'entities' => $this->rows(Entity::query()->orderBy('id')->get(), vectors: true),
            // Who added it stays behind.
            'entity_identifiers' => array_map(
                fn (array $row): array => array_diff_key($row, ['created_by_user_id' => true]),
                $this->rows(EntityIdentifier::query()->orderBy('id')->get()),
            ),
            'entity_refs' => $this->rows(EntityExternalRef::query()->orderBy('id')->get()),
            'entity_relation_types' => $this->rows(EntityRelationType::query()->orderBy('id')->get()),
            'entity_relations' => $this->rows(EntityRelation::query()->orderBy('id')->get()),
            // Mail is not part of it, so neither is what mail is about.
            'entity_links' => array_map(
                fn (array $row): array => array_diff_key($row, ['created_by_user_id' => true, 'run_id' => true]),
                $this->rows(EntityLink::query()->whereNull('email_id')->whereNull('statement_id')->orderBy('id')->get()),
            ),
        ];

        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        file_put_contents("{$directory}/{$file}.json.gz", gzencode($json, 9) ?: throw new RuntimeException('Could not compress the snapshot.'));

        return array_map(count(...), array_filter($data, 'is_array'));
    }

    /**
     * Restore a snapshot into the current account. Ids are new; every
     * reference between rows is remapped. Rows are inserted raw (no casts) so
     * stored values come back exactly, while the model events still fill
     * account_id and rebuild the folder paths.
     *
     * @return array<string, int>
     */
    public function import(string $file, string $disk): array
    {
        $directory = dirname($file).'/files';
        /** @var array<string, mixed> $data */
        $data = json_decode((string) gzdecode((string) file_get_contents($file)), true, flags: JSON_THROW_ON_ERROR);

        if (! in_array($data['format'] ?? null, [1, self::FORMAT], true)) {
            throw new RuntimeException("Unsupported knowledge snapshot format in {$file}.");
        }

        $users = User::query()->pluck('id', 'email');
        /** @var array<string, array<int, int>> $map old id => new id, per kind */
        $map = ['document' => [], 'document_version' => [], 'document_section' => [], 'knowledge_chunk' => [], 'knowledge_fact' => [], 'knowledge_topic' => [], 'knowledge_profile' => [], 'run' => [], 'entity_type' => [], 'entity' => [], 'entity_relation_type' => []];
        // By reference: the map fills up as rows are inserted.
        $ref = function (string $kind, mixed $id) use (&$map): ?int {
            return $id === null ? null : ($map[$kind][(int) $id] ?? null);
        };
        $counts = [];

        foreach ($this->list($data, 'documents') as $row) {
            $document = $this->insert(new Document, [
                ...array_diff_key($row, ['uploaded_by' => true, 'current_version_id' => true]),
                'uploaded_by_user_id' => $users[$row['uploaded_by'] ?? ''] ?? null,
            ]);
            $map['document'][(int) $row['id']] = $document->id;
        }

        foreach ($this->list($data, 'versions') as $row) {
            $documentId = $ref('document', $row['document_id']);
            $folder = 'accounts/'.Tenancy::id()."/documents/{$documentId}/v{$row['version_number']}";
            $path = "{$folder}/{$row['file']}";
            Storage::disk($disk)->put($path, (string) file_get_contents("{$directory}/{$row['file']}"));

            $extracted = null;
            if (is_string($row['extracted'] ?? null) && is_file("{$directory}/{$row['extracted']}")) {
                $extracted = "{$folder}/".pathinfo((string) $row['file'], PATHINFO_FILENAME).'.extracted.json';
                Storage::disk($disk)->put($extracted, (string) file_get_contents("{$directory}/{$row['extracted']}"));
            }

            $version = $this->insert(new DocumentVersion, [
                ...array_diff_key($row, ['uploaded_by' => true, 'file' => true, 'extracted' => true, 'status' => true, 'error' => true]),
                // Format 1 kept how a version was processed on the version itself.
                ...(($row['status'] ?? null) === 'rejected' ? ['rejected_at' => $row['updated_at'] ?? null, 'rejection_reason' => $row['error'] ?? null] : []),
                // Snapshots from before approval existed hold live knowledge.
                'approved_at' => array_key_exists('approved_at', $row) ? $row['approved_at'] : ($row['processed_at'] ?? $row['created_at'] ?? null),
                'document_id' => $documentId,
                'disk' => $disk,
                'path' => $path,
                'extracted_path' => $extracted,
                'uploaded_by_user_id' => $users[$row['uploaded_by'] ?? ''] ?? null,
            ]);
            $map['document_version'][(int) $row['id']] = $version->id;
        }

        foreach ($this->list($data, 'documents') as $row) {
            Document::query()->whereKey($ref('document', $row['id']))->update(['current_version_id' => $ref('document_version', $row['current_version_id'])]);
        }

        foreach ($data['format'] === 1 ? $this->runsFromVersions($data) : $this->list($data, 'runs') as $row) {
            $run = $this->insert(new Run, [
                ...$row,
                'document_version_id' => $ref('document_version', $row['document_version_id']),
                'previous_run_id' => $ref('run', $row['previous_run_id'] ?? null),
            ]);
            $map['run'][(int) $row['id']] = $run->id;

            if ($data['format'] === 1 && $row['status'] === 'action_required') {
                $this->insert(new RunStep, ['run_id' => $run->id, 'step' => 'confirm_publish', 'status' => 'waiting', 'attempts' => 1, 'requires_confirmation' => true, 'asked' => 'admins', 'channel' => 'app', 'started_at' => $row['worked_at']]);
            }
        }

        foreach ($this->list($data, 'steps') as $row) {
            // Format 1: a version had one run, numbered like the version.
            $run = $ref('run', $row['run_id'] ?? $row['document_version_id']);

            if ($run !== null) {
                $this->insert(new RunStep, [...array_diff_key($row, ['document_version_id' => true]), 'run_id' => $run]);
            }
        }

        foreach ($this->list($data, 'sections') as $row) {
            $section = $this->insert(new DocumentSection, [
                ...$row,
                'document_id' => $ref('document', $row['document_id']),
                'document_version_id' => $ref('document_version', $row['document_version_id']),
                'parent_id' => $ref('document_section', $row['parent_id']),
                'previous_section_id' => $ref('document_section', $row['previous_section_id']),
            ]);
            $map['document_section'][(int) $row['id']] = $section->id;
        }

        foreach ($this->list($data, 'chunks') as $row) {
            $chunk = $this->insert(new KnowledgeChunk, [
                ...$this->vector($row),
                'source_id' => $ref((string) $row['source_type'], $row['source_id']),
                'document_id' => $ref('document', $row['document_id']),
                'section_id' => $ref('document_section', $row['section_id']),
            ]);
            $map['knowledge_chunk'][(int) $row['id']] = $chunk->id;
        }

        foreach ($this->list($data, 'facts') as $row) {
            $fact = $this->insert(new KnowledgeFact, [
                ...array_diff_key($this->vector($row), ['superseded_by_id' => true, 'related_fact_id' => true]),
                'source_id' => $ref((string) $row['source_type'], $row['source_id']),
                'document_id' => $ref('document', $row['document_id']),
                'document_version_id' => $ref('document_version', $row['document_version_id']),
                'section_id' => $ref('document_section', $row['section_id']),
                'chunk_id' => $ref('knowledge_chunk', $row['chunk_id']),
            ]);
            $map['knowledge_fact'][(int) $row['id']] = $fact->id;
        }

        foreach ($this->list($data, 'facts') as $row) {
            if ($row['superseded_by_id'] !== null || ($row['related_fact_id'] ?? null) !== null) {
                KnowledgeFact::query()->whereKey($ref('knowledge_fact', $row['id']))->update([
                    'superseded_by_id' => $ref('knowledge_fact', $row['superseded_by_id']),
                    'related_fact_id' => $ref('knowledge_fact', $row['related_fact_id'] ?? null),
                ]);
            }
        }

        // Parents first (ordered by depth on export); paths and depths are
        // rebuilt from the new parent ids by the model.
        foreach ($this->list($data, 'topics') as $row) {
            $topic = $this->insert(new KnowledgeTopic, [...$this->vector($row), 'parent_id' => $ref('knowledge_topic', $row['parent_id']), 'path' => '']);
            $map['knowledge_topic'][(int) $row['id']] = $topic->id;
        }

        foreach ($this->list($data, 'summaries') as $row) {
            $id = $ref((string) $row['summarizable_type'], $row['summarizable_id']);

            if ($id !== null) {
                $this->insert(new KnowledgeSummary, [...$row, 'summarizable_id' => $id]);
            }
        }

        foreach ($this->list($data, 'links') as $row) {
            $id = $ref((string) $row['linkable_type'], $row['linkable_id']);
            $topic = $ref('knowledge_topic', $row['topic_id']);

            if ($id !== null && $topic !== null) {
                $this->insert(new KnowledgeTopicLink, [...$row, 'topic_id' => $topic, 'linkable_id' => $id]);
            }
        }

        foreach ($this->list($data, 'profiles') as $row) {
            $profile = KnowledgeProfile::query()->first() ?? $this->insert(new KnowledgeProfile, $row);
            $map['knowledge_profile'][(int) $row['id']] = $profile->id;
        }

        foreach ($this->list($data, 'usage') as $row) {
            $this->insert(new AiUsageRecord, [
                ...$row,
                'run_id' => $ref('run', $row['run_id'] ?? null),
                'subject_id' => $row['subject_type'] === null ? null : $ref((string) $row['subject_type'], $row['subject_id']),
            ]);
        }

        $this->importEntities($data, $map, $ref);

        foreach ($map as $kind => $ids) {
            $counts[$kind] = count($ids);
        }

        return $counts;
    }

    /**
     * What the knowledge is about; a snapshot from before that has none.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array<int, int>>  $map
     * @param  \Closure(string, mixed): ?int  $ref
     */
    private function importEntities(array $data, array &$map, \Closure $ref): void
    {
        foreach ($this->list($data, 'entity_types') as $row) {
            $map['entity_type'][(int) $row['id']] = $this->insert(new EntityType, $row)->id;
        }

        foreach ($this->list($data, 'entities') as $row) {
            $map['entity'][(int) $row['id']] = $this->insert(new Entity, [...$this->vector($row), 'entity_type_id' => $ref('entity_type', $row['entity_type_id'])])->id;
        }

        foreach ($this->list($data, 'entity_identifiers') as $row) {
            $this->insert(new EntityIdentifier, [...$row, 'entity_id' => $ref('entity', $row['entity_id'])]);
        }

        foreach ($this->list($data, 'entity_refs') as $row) {
            $this->insert(new EntityExternalRef, [...$row, 'entity_id' => $ref('entity', $row['entity_id'])]);
        }

        foreach ($this->list($data, 'entity_relation_types') as $row) {
            $map['entity_relation_type'][(int) $row['id']] = $this->insert(new EntityRelationType, [
                ...$row,
                'from_entity_type_id' => $ref('entity_type', $row['from_entity_type_id']),
                'to_entity_type_id' => $ref('entity_type', $row['to_entity_type_id']),
            ])->id;
        }

        foreach ($this->list($data, 'entity_relations') as $row) {
            $this->insert(new EntityRelation, [
                ...$row,
                'entity_relation_type_id' => $ref('entity_relation_type', $row['entity_relation_type_id']),
                'from_entity_id' => $ref('entity', $row['from_entity_id']),
                'to_entity_id' => $ref('entity', $row['to_entity_id']),
            ]);
        }

        foreach ($this->list($data, 'entity_links') as $row) {
            $targets = [
                'knowledge_fact_id' => $ref('knowledge_fact', $row['knowledge_fact_id']),
                'document_version_id' => $ref('document_version', $row['document_version_id']),
                'knowledge_topic_id' => $ref('knowledge_topic', $row['knowledge_topic_id']),
            ];

            if (array_filter($targets) !== []) {
                $this->insert(new EntityLink, [...$row, ...$targets, 'entity_id' => $ref('entity', $row['entity_id'])]);
            }
        }
    }

    /**
     * Format 1: the one run each version had, from the status it was left with.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function runsFromVersions(array $data): array
    {
        return array_map(function (array $row): array {
            $status = (string) ($row['status'] ?? 'ready');
            $published = array_key_exists('approved_at', $row) ? $row['approved_at'] !== null : true;

            return [
                'id' => $row['id'],
                'document_version_id' => $row['id'],
                'kind' => 'learn',
                'trigger' => 'upload',
                'title' => $row['original_filename'] ?? null,
                'status' => match (true) {
                    $status === 'failed' => 'failed',
                    $status === 'review' && ! $published => 'action_required',
                    default => 'done',
                },
                'outcome' => match (true) {
                    $status === 'failed' => null,
                    $status === 'rejected' => 'rejected',
                    $status === 'review' && ! $published => 'added',
                    default => 'published',
                },
                'error' => $status === 'rejected' ? null : ($row['error'] ?? null),
                'started_at' => $row['created_at'] ?? null,
                'worked_at' => $status === 'failed' ? null : ($row['processed_at'] ?? $row['updated_at'] ?? null),
                'finished_at' => $row['processed_at'] ?? $row['updated_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }, $this->list($data, 'versions'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function list(array $data, string $key): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = is_array($data[$key] ?? null) ? $data[$key] : [];

        return $rows;
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    private function insert(Model $model, array $attributes): Model
    {
        unset($attributes['id']);

        // An older snapshot may hold what has since been dropped.
        $columns = $this->columns[$model->getTable()] ??= array_flip(Schema::getColumnListing($model->getTable()));

        $model->setRawAttributes(array_intersect_key($attributes, $columns));
        $model->save();

        return $model;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function vector(array $row): array
    {
        if (is_string($row['embedding'] ?? null)) {
            $row['embedding'] = '['.implode(',', self::unpack($row['embedding'])).']';
        }

        return $row;
    }

    /**
     * @param  iterable<Model>  $models
     * @return list<array<string, mixed>>
     */
    private function rows(iterable $models, bool $vectors = false): array
    {
        $rows = [];

        foreach ($models as $model) {
            $row = $this->raw($model, ['account_id', 'search_vector']);

            if ($vectors && is_string($row['embedding'] ?? null)) {
                $row['embedding'] = self::pack($row['embedding']);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The row as stored, minus what the import derives itself.
     *
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    private function raw(Model $model, array $except): array
    {
        return array_diff_key($model->getAttributes(), array_flip($except));
    }

    /**
     * pgvector text ("[0.1,0.2,…]") to base64 float32: a quarter of the size.
     */
    public static function pack(string $vector): string
    {
        /** @var list<float> $values */
        $values = json_decode($vector, true, flags: JSON_THROW_ON_ERROR);

        return base64_encode(pack('g*', ...$values));
    }

    /**
     * @return list<float>
     */
    public static function unpack(string $packed): array
    {
        $values = unpack('g*', (string) base64_decode($packed, true));

        return $values === false ? [] : array_values(array_map(floatval(...), $values));
    }
}
