<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Jobs\Concerns\DispatchesOnCommit;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\RunStep;
use App\Services\Knowledge\Ai\Agents\SectionEnricher;
use App\Services\Knowledge\Ai\AiCallDetails;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRunner;
use App\Services\Knowledge\Ai\Batch\BatchStatus;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Runs\LearnRunFinisher;
use App\Services\Runs\RunRecorder;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Checks a version's enrichment batch and, once the provider is done, stores
 * its summaries and facts and finishes the pipeline.
 */
class CollectEnrichmentBatch extends KnowledgeJob implements ShouldBeUnique
{
    use DispatchesOnCommit;

    public function uniqueId(): string
    {
        return (string) ($this->runId ?? 'version-'.$this->versionId);
    }

    public function handle(BatchRunner $batches, SectionEnrichment $enrichment, AiGateway $ai, RunRecorder $steps, LearnRunFinisher $finisher): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);
        $run = $this->currentRun();

        $record = RunStep::query()
            ->where('run_id', $run->id)
            ->where('step', RunStepType::Enrich)
            ->where('status', StepStatus::Running)
            ->whereNotNull('provider_batch_id')
            ->first();

        if ($record === null) {
            return;
        }

        $status = $batches->status((string) $record->provider_batch_id);

        if ($status->state === BatchStatus::PENDING) {
            return;
        }

        if ($status->state === BatchStatus::FAILED) {
            $steps->finish($record, $status->error ?? __('The batch failed.'));
            // Still searchable (or reviewable): only the summaries and facts are missing.
            $finisher->finish($run, $version, $status->error ?? (string) __('The batch failed.'));

            return;
        }

        $sections = DocumentSection::query()->with('chunks')->where('document_version_id', $version->id)->get()->keyBy('id');
        $facts = 0;
        $failed = 0;

        foreach ($status->results as $result) {
            $section = $sections->get((int) str_replace('section:', '', $result->customId));

            if ($section === null || $result->structured === null) {
                $failed++;

                continue;
            }

            $ai->record('summary', $version, $ai->provider(), $result->model, $result->inputTokens, $result->cachedInputTokens, $result->outputTokens, batch: true, details: new AiCallDetails(
                agent: class_basename(SectionEnricher::class),
                output: (string) json_encode($result->structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ));
            $facts += $enrichment->apply($section, $version, $result->structured, $result->model);
        }

        $steps->finish($record, meta: ['summaries' => count($status->results) - $failed, 'facts' => $facts, 'failed_requests' => $failed]);

        FinishEnrichment::dispatch($version->id, $run->id);
    }
}
