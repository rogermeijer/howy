<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunStepType;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRunner;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Runs\LearnRunFinisher;
use App\Services\Runs\RunRecorder;
use Throwable;

/**
 * Step 5: summaries and facts per section. Unchanged sections are carried
 * over for free and short ones stand as their own summary; the rest is asked
 * about right away, several sections at a time (or goes to the batch API). A
 * published document stays searchable meanwhile.
 */
class EnrichDocumentVersion extends KnowledgeJob
{
    public function handle(AiGateway $ai, SectionEnrichment $enrichment, RunRecorder $steps, BatchRunner $batches, LearnRunFinisher $finisher): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);
        $run = $this->currentRun();

        if (! $ai->enabled()) {
            $steps->skip($run, RunStepType::Enrich, 'No AI provider configured.');
            $finisher->finish($run, $version);

            return;
        }

        $carried = $enrichment->carryOver($version);
        $waiting = $enrichment->pending($version);
        $pending = $enrichment->settle($version, $waiting);
        $meta = [
            'carried_summaries' => $carried['summaries'],
            'carried_facts' => $carried['facts'],
            'expired_facts' => $carried['expired'],
            'own_summaries' => $waiting->count() - $pending->count(),
            'requests' => $pending->count(),
        ];

        if ($pending->isEmpty()) {
            $steps->finish($steps->start($run, RunStepType::Enrich, meta: $meta));
            FinishEnrichment::dispatch($version->id, $run->id);

            return;
        }

        $requests = array_values($pending->map(fn (DocumentSection $section) => $enrichment->request($section, $version))->all());

        if ($this->inBatch(count($requests))) {
            // Collected by knowledge:poll-batches when the provider is done.
            $steps->start($run, RunStepType::Enrich, $batches->submit($requests), $meta);

            return;
        }

        $record = $steps->start($run, RunStepType::Enrich, meta: $meta);
        $results = $ai->structuredMany($requests, $version);
        $facts = 0;
        $failed = 0;

        // Applied in the order of the document, whatever order they came back in.
        foreach ($requests as $index => $request) {
            $result = $results[$request->customId];

            // One section's summary failing does not cost the others theirs.
            if ($result instanceof Throwable) {
                report($result);
                $failed++;

                continue;
            }

            $facts += $enrichment->apply($pending[$index], $version, $result, $ai->modelFor($request->step));
        }

        $steps->finish(
            $record,
            $failed === count($requests) ? (string) __('The summaries could not be made.') : null,
            ['summaries' => count($requests) - $failed, 'facts' => $facts, 'failed_requests' => $failed],
        );

        if ($failed === count($requests)) {
            $finisher->finish($run, $version, (string) __('The summaries could not be made.'));

            return;
        }

        FinishEnrichment::dispatch($version->id, $run->id);
    }

    /**
     * Right away, unless the batch API is asked for: always, or for a version
     * with so many sections that half the price is worth a day's wait.
     */
    private function inBatch(int $requests): bool
    {
        $from = (int) config('knowledge.enrichment.batch_from');

        return config('knowledge.enrichment.mode') === 'batch' || ($from > 0 && $requests >= $from);
    }
}
