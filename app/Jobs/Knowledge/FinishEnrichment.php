<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeSummary;
use App\Models\Run;
use App\Services\Knowledge\Ai\Agents\DocumentSummarizer;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Enrichment\TopicOrganizer;
use App\Services\Knowledge\Entities\DocumentEntities;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Review\DocumentFit;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Knowledge\TokenEstimator;
use App\Services\Runs\LearnRunFinisher;
use App\Services\Runs\RunRecorder;
use Throwable;

/**
 * Step 6: the document summary (from the section summaries), filing the
 * sections into folders, and embedding the new facts. Then a published
 * version is ready and the overviews of the folders it touched are refreshed;
 * a new one has its facts held against what is known, and itself against what
 * the knowledge base is about, and is ready for approval; the folders wait for
 * that.
 */
class FinishEnrichment extends KnowledgeJob
{
    public function handle(AiGateway $ai, TopicOrganizer $topics, RunRecorder $steps, TokenEstimator $tokens, FactReconciler $reconciler, DocumentFit $fit, DocumentEntities $entities, LearnRunFinisher $finisher): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);
        $run = $this->currentRun();

        $this->summarize($version, $ai, $tokens);

        if (! $this->doneBefore($run, RunStepType::Topics)) {
            $steps->run($run, RunStepType::Topics, fn (): array => $topics->organize($version));
        }

        $steps->run($run, RunStepType::EmbedFacts, function () use ($version, $ai): array {
            $facts = KnowledgeFact::query()->where('document_version_id', $version->id)->whereNull('embedding')->get();

            $vectors = $ai->embed(
                array_values($facts->map(fn (KnowledgeFact $fact): string => trim(($fact->subject ? $fact->subject.': ' : '').$fact->statement))->all()),
                'embed',
                $version,
            );

            foreach ($vectors as $index => $vector) {
                $facts[$index]->update(['embedding' => $vector, 'embedding_model' => config('knowledge.embeddings.model')]);
            }

            return ['embedded' => count($vectors)];
        });

        $this->recognise($version, $run, $steps, $entities);

        if (! $version->isApproved()) {
            // What it would add, held against what is known, for the reviewer.
            try {
                $steps->run($run, RunStepType::Reconcile, fn (): array => $reconciler->reconcile($version));
            } catch (Throwable $e) {
                if (! $this->isLastAttempt()) {
                    throw $e;
                }

                // Reviewable without it: the facts are shown as not checked.
                report($e);
            }

            $this->judgeFit($version, $run, $steps, $fit);
            $finisher->finish($run, $version);
            $version->document->touch();

            return;
        }

        $finisher->finish($run, $version);
        $version->document->touch();

        RefreshTopicSummaries::dispatchOnCommit();
    }

    /**
     * Which client, project and so on it is about, before it is held against
     * anything: that decides what it is held against.
     */
    private function recognise(DocumentVersion $version, Run $run, RunRecorder $steps, DocumentEntities $entities): void
    {
        if (! $entities->enabled() || $this->doneBefore($run, RunStepType::Entities)) {
            return;
        }

        try {
            $steps->run($run, RunStepType::Entities, fn (): array => $entities->recognise($version, $run));
        } catch (Throwable $e) {
            if (! $this->isLastAttempt()) {
                throw $e;
            }

            // It is taken to be about the whole organisation, as before.
            report($e);
        }
    }

    /**
     * Whether it belongs here at all, once all there is to know of it is known.
     */
    private function judgeFit(DocumentVersion $version, Run $run, RunRecorder $steps, DocumentFit $fit): void
    {
        if ($this->doneBefore($run, RunStepType::Fit)) {
            return;
        }

        if (! $fit->canJudge()) {
            $steps->skip($run, RunStepType::Fit, (string) __('There is nothing approved yet to hold it against.'));

            return;
        }

        try {
            $steps->run($run, RunStepType::Fit, function () use ($version, $fit): array {
                $fit->judge($version);

                return [];
            });
        } catch (Throwable $e) {
            if (! $this->isLastAttempt()) {
                throw $e;
            }

            // Reviewable without it.
            report($e);
        }
    }

    /**
     * This job is tried again after a later step failed: what succeeded then
     * is not asked, and paid for, a second time.
     */
    private function doneBefore(Run $run, RunStepType $step): bool
    {
        return $this->attempts() > 1
            && $run->steps()->where('step', $step)->where('status', StepStatus::Succeeded)->exists();
    }

    /**
     * Built from the section summaries; skipped when they did not change.
     */
    private function summarize(DocumentVersion $version, AiGateway $ai, TokenEstimator $tokens): void
    {
        $sections = DocumentSection::query()->with('summary')->where('document_version_id', $version->id)->orderBy('ordinal')->get();

        $outline = $sections->map(fn (DocumentSection $section): string => str_repeat('  ', max(0, $section->level - 1)).'- '.($section->heading ?? '(introduction)').($section->summary ? ': '.$section->summary->text : ''))->implode("\n");
        $hash = hash('sha256', $outline);

        // Processed again, or this job tried again: it has it already.
        if (KnowledgeSummary::query()->where('summarizable_type', 'document_version')->where('summarizable_id', $version->id)->where('input_hash', $hash)->exists()) {
            return;
        }

        $previous = $version->previous();
        $carried = $previous === null ? null : KnowledgeSummary::query()
            ->where('summarizable_type', 'document_version')
            ->where('summarizable_id', $previous->id)
            ->where('input_hash', $hash)
            ->first();

        if ($carried !== null) {
            KnowledgeSummary::query()->where('summarizable_type', 'document_version')->where('summarizable_id', $version->id)->delete();
            $carried->replicate(['account_id'])->fill(['summarizable_id' => $version->id])->save();

            return;
        }

        $summary = trim((string) ($ai->structured(new DocumentSummarizer, KnowledgeLanguage::instruction()."\nDocument: {$version->document->title}\n\n{$outline}", 'summary', $version)['summary'] ?? ''));

        if ($summary !== '') {
            KnowledgeSummary::query()->updateOrCreate(
                ['summarizable_type' => 'document_version', 'summarizable_id' => $version->id],
                ['text' => $summary, 'token_count' => $tokens->count($summary), 'input_hash' => $hash, 'model' => $ai->modelFor('summary')],
            );
        }
    }
}
