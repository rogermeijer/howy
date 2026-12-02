<?php

namespace App\Jobs\Knowledge;

use App\Models\DocumentVersion;
use App\Services\Runs\RunLedger;
use Illuminate\Support\Facades\Bus;

/**
 * Starts (or restarts) the pipeline for a document version: every step is a
 * job in one chain, so a failed step stops the rest and can be retried on its
 * own with "Process again".
 */
class ProcessDocumentVersion extends KnowledgeJob
{
    public int $tries = 1;

    public function handle(RunLedger $ledger): void
    {
        $version = DocumentVersion::query()->find($this->versionId);

        if ($version === null) {
            return;
        }

        $run = $this->currentRun();
        $ledger->begin($run);

        // A version waiting for review is held against what is known first;
        // placing it starts the rest.
        $steps = $version->isApproved()
            ? [new ExtractDocumentText($version->id, $run->id), ...self::afterPlacement($version->id, $run->id)]
            : [new ExtractDocumentText($version->id, $run->id), new PlaceDocumentVersion($version->id, $run->id)];

        Bus::chain($steps)->onQueue((string) config('knowledge.queue'))->dispatch();
    }

    /**
     * @return list<KnowledgeJob>
     */
    public static function afterPlacement(int $versionId, int $runId): array
    {
        return [
            new BuildDocumentStructure($versionId, $runId),
            new ContextualizeChunks($versionId, $runId),
            new EmbedChunks($versionId, $runId),
            new EnrichDocumentVersion($versionId, $runId),
        ];
    }
}
