<?php

namespace App\Jobs\Knowledge;

use App\Enums\Locale;
use App\Enums\RunStepType;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\Run;
use App\Services\Knowledge\Ai\Agents\ContextLineWriter;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\Ai\PromptCache;
use App\Services\Knowledge\Extraction\Block;
use App\Services\Knowledge\TokenEstimator;
use App\Services\Runs\RunRecorder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Step 3: give every new chunk a context line. Chunks reused from the previous
 * version already have one. Groups of chunks share one request whose prefix is
 * the whole document, so the document is paid for once and then read from the
 * provider's prompt cache.
 */
class ContextualizeChunks extends KnowledgeJob
{
    public function handle(AiGateway $ai, RunRecorder $steps, TokenEstimator $tokens): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);
        $run = $this->currentRun();

        if (! $ai->enabled()) {
            $steps->skip($run, RunStepType::Contextualize, 'No AI provider configured.');

            return;
        }

        if (config('knowledge.chunking.context_lines') === 'off') {
            $steps->skip($run, RunStepType::Contextualize, 'Context lines are turned off.');

            return;
        }

        try {
            $this->contextualize($run, $version, $ai, $steps, $tokens);
        } catch (Throwable $e) {
            // Context lines improve retrieval but are not required for it.
            if (! $this->isLastAttempt()) {
                throw $e;
            }

            report($e);
        }
    }

    private function contextualize(Run $run, DocumentVersion $version, AiGateway $ai, RunRecorder $steps, TokenEstimator $tokens): void
    {
        $steps->run($run, RunStepType::Contextualize, function () use ($version, $ai, $tokens): array {
            $chunks = KnowledgeChunk::query()
                ->with('section')
                ->where('source_type', 'document_version')
                ->where('source_id', $version->id)
                ->whereNull('context')
                ->orderBy('ordinal')
                ->get();

            if ($chunks->isEmpty()) {
                return ['contextualized' => 0, 'requests' => 0];
            }

            $document = $this->documentText($version, $tokens);
            $agent = new ContextLineWriter('cc-doc-version-'.$version->id);
            $groups = [];
            $requests = [];

            foreach ($chunks->chunk((int) config('knowledge.chunking.context_group_size')) as $index => $group) {
                $groups['group:'.$index] = $group;
                $requests[] = new BatchRequest('group:'.$index, $agent, $document.$this->fragments($group, $version->document->language), 'context');
            }

            // Every request starts with the document: the first one writes it
            // to the provider's cache, the others read it from there.
            $results = $ai->structuredMany($requests, $version, sharedStart: true);
            $written = 0;
            $failure = null;

            foreach ($groups as $id => $group) {
                $result = $results[$id];

                if ($result instanceof Throwable) {
                    $failure ??= $result;

                    continue;
                }

                /** @var list<array{id: int, context: string}> $contexts */
                $contexts = $result['contexts'] ?? [];

                foreach ($contexts as $context) {
                    $chunk = $group->firstWhere('id', $context['id']);

                    if ($chunk !== null && trim($context['context']) !== '') {
                        $chunk->update(['context' => trim($context['context'])]);
                        $written++;
                    }
                }
            }

            // What came back is kept; a retry asks for the rest only.
            if ($failure !== null) {
                throw $failure;
            }

            $requests = count($requests);

            return ['contextualized' => $written, 'requests' => $requests];
        });
    }

    /**
     * The stable prefix: identical for every group of this version.
     */
    private function documentText(DocumentVersion $version, TokenEstimator $tokens): string
    {
        $blocks = ExtractDocumentText::load($version)->blocks;
        $text = implode("\n\n", array_map(
            fn (Block $block): string => $block->isHeading() ? str_repeat('#', max(1, $block->level)).' '.$block->text : $block->text,
            $blocks,
        ));

        // A very long document: its outline stands in for the full text.
        if ($tokens->count($text) > (int) config('knowledge.chunking.full_document_max_tokens')) {
            $text = implode("\n", array_map(
                fn (Block $block): string => str_repeat('  ', max(0, $block->level - 1)).'- '.$block->text,
                array_values(array_filter($blocks, fn (Block $block): bool => $block->isHeading())),
            ));
        }

        return "<document title=\"{$version->document->title}\">\n{$text}\n</document>\n\n".PromptCache::MARK;
    }

    /**
     * The fragments, after the language their lines are written in: the
     * document's own, said outright. Left to guess it, a model once wrote a
     * third of an English contract's lines in Spanish.
     *
     * @param  Collection<int, KnowledgeChunk>  $group
     */
    private function fragments(Collection $group, Locale $language): string
    {
        return "Write in: {$language->label()} ({$language->value})\n\n<fragments>\n".$group->map(fn (KnowledgeChunk $chunk): string => "<fragment id=\"{$chunk->id}\" section=\"".e($chunk->section->heading_path ?? '')."\">\n{$chunk->content}\n</fragment>")
            ->implode("\n")."\n</fragments>";
    }
}
