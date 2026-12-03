<?php

namespace App\Services\Knowledge\Enrichment;

use App\Enums\FactStatus;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Services\Knowledge\Ai\Agents\TopicSummarizer;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\KnowledgeLanguage;
use Throwable;

/**
 * Rewrites the overviews of folders whose content changed, deepest first, so
 * a folder's overview is built from its subfolders' fresh overviews. Each
 * claim in an overview cites a numbered source.
 */
class TopicSummaryWriter
{
    private const int MAX_SOURCES = 40;

    public function __construct(private readonly AiGateway $ai) {}

    /**
     * Rewrite the overviews of the stale folders, deepest first: a folder's
     * overview is written from its subfolders', so one level is asked about
     * together and the level above it after that. A folder whose material is
     * what its overview was written from keeps it, unasked.
     */
    public function refreshStale(): int
    {
        $refreshed = 0;

        $levels = KnowledgeTopic::query()->where('summary_stale', true)->orderByDesc('depth')->get()->groupBy('depth');

        foreach ($levels as $topics) {
            $requests = [];
            $hashes = [];

            foreach ($topics as $topic) {
                $material = $this->material($topic);
                $prompt = KnowledgeLanguage::instruction()."\nFolder: {$topic->name}".($topic->description ? " — {$topic->description}" : '')."\n\n{$material}";
                $hash = hash('sha256', $prompt);

                if ($material === '') {
                    $topic->update(['summary' => null, 'summary_stale' => false, 'summary_input_hash' => null]);
                    $refreshed++;

                    continue;
                }

                if ($topic->summary !== null && $topic->summary_input_hash === $hash) {
                    $topic->update(['summary_stale' => false]);

                    continue;
                }

                $hashes['topic:'.$topic->id] = $hash;
                $requests[] = new BatchRequest('topic:'.$topic->id, new TopicSummarizer, $prompt, 'topic_summary', $topic);
            }

            $results = $this->ai->structuredMany($requests);
            $failure = null;

            foreach ($topics as $topic) {
                $result = $results['topic:'.$topic->id] ?? null;

                if ($result === null) {
                    continue;
                }

                if ($result instanceof Throwable) {
                    $failure ??= $result;

                    continue;
                }

                $summary = trim((string) ($result['summary'] ?? '')) ?: null;
                $topic->update(['summary' => $summary, 'summary_stale' => false, 'summary_input_hash' => $summary === null ? null : $hashes['topic:'.$topic->id]]);
                $refreshed++;
            }

            // The level above is written from this one: not from half of it.
            if ($failure !== null) {
                throw $failure;
            }
        }

        return $refreshed;
    }

    private function material(KnowledgeTopic $topic): string
    {
        $sources = [];

        foreach ($topic->children()->whereNotNull('summary')->get() as $child) {
            $sources[] = "Subfolder {$child->name}: {$child->summary}";
        }

        $sectionIds = KnowledgeTopicLink::query()
            ->where('topic_id', $topic->id)
            ->where('linkable_type', 'document_section')
            ->pluck('linkable_id');

        // Only what is live: a version waiting for review has no say yet.
        $sections = DocumentSection::query()
            ->with(['summary', 'document'])
            ->whereKey($sectionIds)
            ->whereIn('document_version_id', Document::query()->whereNull('ignored_at')->select('current_version_id'))
            ->get();

        foreach ($sections as $section) {
            $facts = KnowledgeFact::query()
                ->where('section_id', $section->id)
                ->whereIn('status', FactStatus::live())
                ->pluck('statement')
                ->map(fn (string $statement): string => '  - '.$statement)
                ->implode("\n");

            $sources[] = "{$section->document->title} › {$section->heading_path}: ".($section->summary->text ?? '').($facts !== '' ? "\n{$facts}" : '');
        }

        $sources = array_slice($sources, 0, self::MAX_SOURCES);

        return implode("\n", array_map(fn (string $source, int $index): string => '['.($index + 1).'] '.$source, $sources, array_keys($sources)));
    }
}
