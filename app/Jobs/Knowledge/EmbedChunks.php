<?php

namespace App\Jobs\Knowledge;

use App\Enums\RunStepType;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\RunStep;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\ChunkText;
use App\Services\Runs\RunRecorder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Step 4: embed the chunks that have no embedding yet, then, for a published
 * version, make it the searchable one. Without an AI provider the chunks
 * still become current, so the document is at least findable by full-text
 * search. A version waiting for review stays out of search until approved.
 */
class EmbedChunks extends KnowledgeJob
{
    public function handle(AiGateway $ai, RunRecorder $steps): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);
        $run = $this->currentRun();

        $model = (string) config('knowledge.embeddings.model');

        $embed = function () use ($version, $ai, $model): array {
            $chunks = KnowledgeChunk::query()
                ->with('section')
                ->where('source_type', 'document_version')
                ->where('source_id', $version->id)
                ->where(fn ($query) => $query->whereNull('embedding')->orWhere('embedding_model', '!=', $model))
                ->orderBy('ordinal')
                ->get();

            $texts = $chunks->map(fn (KnowledgeChunk $chunk): string => ChunkText::forEmbedding(
                $chunk,
                $version->document->title,
                $chunk->section->heading_path ?? '',
            ))->all();

            foreach ($ai->embed(array_values($texts), 'embed', $version) as $index => $vector) {
                $chunks[$index]->update(['embedding' => $vector, 'embedding_model' => $model]);
            }

            return ['embedded' => count($texts)];
        };

        $error = null;

        if ($ai->enabled()) {
            try {
                $steps->run($run, RunStepType::Embed, $embed);
            } catch (Throwable $e) {
                if (! $this->isLastAttempt()) {
                    throw $e;
                }

                // Without (all) embeddings the document is still found by text.
                report($e);
                $error = (string) __('Indexing for meaning failed; the document is searchable by text.');
            }
        } else {
            $steps->skip($run, RunStepType::Embed, 'No AI provider configured; searchable by text only.');
        }

        DB::transaction(function () use ($run, $version, $error): void {
            if ($version->isApproved()) {
                $version->makeCurrent();
            }

            $version->update(['processed_at' => now()]);
            $version->document->touch();
            $run->update(['error' => $error]);

            // From here on it is usable, whatever comes of the steps after it.
            $step = RunStep::query()->where('run_id', $run->id)->where('step', RunStepType::Embed)->sole();
            $step->update(['meta' => [...($step->meta ?? []), 'settled' => true]]);
        });
    }
}
