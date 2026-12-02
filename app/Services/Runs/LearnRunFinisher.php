<?php

namespace App\Services\Runs;

use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Models\DocumentVersion;
use App\Models\Run;

/**
 * The one way out for a run that learns from a document, once its content is
 * usable: a published version is done, a new one waits for an administrator.
 * What failed after that is a note on it, not a failed run.
 */
class LearnRunFinisher
{
    public function __construct(
        private readonly RunLedger $ledger,
        private readonly RunRecorder $steps,
    ) {}

    public function finish(Run $run, DocumentVersion $version, ?string $error = null): void
    {
        if ($version->isApproved()) {
            $this->ledger->complete($run, RunOutcome::Published, $error);

            return;
        }

        $this->steps->wait($run, RunStepType::ConfirmPublish);
        $this->ledger->complete($run, RunOutcome::Added, $error);
    }
}
