<?php

namespace App\Services\Runs;

use App\Enums\RunKind;
use App\Enums\RunTrigger;
use App\Jobs\Knowledge\ProcessDocumentVersion;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Starts (or starts again) the run that learns from a document version. The
 * run it had before makes way and stays as history; run again, it keeps its
 * place under the mail that brought the file.
 */
class DocumentRuns
{
    public function __construct(private readonly RunLedger $ledger) {}

    /**
     * @param  bool  $afresh  read everything anew, instead of keeping what reads the same (SectionReuse)
     */
    public function start(DocumentVersion $version, RunTrigger $trigger, ?Run $parent = null, ?User $by = null, bool $afresh = false): Run
    {
        $run = DB::transaction(function () use ($version, $trigger, $parent, $by): Run {
            $previous = $version->currentRun()->first();

            if ($previous !== null) {
                $this->ledger->supersede($previous);
            }

            // Judged anew at the end of it, and chosen anew after that. What was
            // left out of a published version stays out.
            $version->update(['fit' => null, 'review_choice' => null, ...($version->isApproved() ? [] : ['left_out' => null])]);

            return $this->ledger->start(
                RunKind::Learn,
                $trigger,
                version: $version,
                parent: $parent ?? $previous?->parent,
                by: $by,
                previous: $previous,
            );
        });

        $version->unsetRelation('currentRun');
        dispatch((new ProcessDocumentVersion($version->id, $run->id))->afresh($afresh))->afterCommit();

        return $run;
    }
}
