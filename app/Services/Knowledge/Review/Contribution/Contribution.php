<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\RunKind;
use App\Enums\RunStepType;
use App\Models\Email;
use App\Models\Run;
use Illuminate\Support\Collection;

/**
 * What one mail or one upload brought, whatever runs it set off: the thing
 * that is checked on one page and approved in one go.
 */
class Contribution
{
    /**
     * @param  Run  $root  the run at the top: reading the mail, or learning from the upload
     * @param  Email|null  $email  the mail it came with
     * @param  Collection<int, Run>  $texts  the runs that learn from what the mail says
     * @param  Collection<int, Run>  $documents  the runs that learn from its documents
     */
    public function __construct(
        public readonly Run $root,
        public readonly ?Email $email,
        public readonly Collection $texts,
        public readonly Collection $documents,
    ) {}

    /**
     * Runs whose statements wait to be decided on.
     *
     * @return Collection<int, Run>
     */
    public function waitingTexts(): Collection
    {
        return $this->texts->filter(fn (Run $run): bool => $run->waitingStep(RunStepType::ConfirmStatements) !== null)->values();
    }

    /**
     * Documents that wait to be published, the newest version of one first.
     *
     * @return Collection<int, Run>
     */
    public function waitingDocuments(): Collection
    {
        return $this->documents
            ->filter(fn (Run $run): bool => $run->documentVersion !== null
                && $run->waitingStep(RunStepType::ConfirmPublish) !== null
                && ! $run->documentVersion->isApproved()
                && ! $run->documentVersion->isRejected())
            ->sortBy(fn (Run $run): array => [(int) $run->documentVersion?->document_id, -(int) $run->documentVersion?->version_number])
            ->values();
    }

    /**
     * It went through what is known already and is not sure of some of it.
     */
    public function waitsForNames(): bool
    {
        return $this->root->kind === RunKind::Link && $this->root->waitingStep(RunStepType::ConfirmEntities) !== null;
    }

    public function waits(): bool
    {
        return $this->waitingTexts()->isNotEmpty() || $this->waitingDocuments()->isNotEmpty() || $this->waitsForNames()
            || ($this->root->kind === RunKind::Correct && $this->root->waitingStep(RunStepType::ConfirmCorrection) !== null);
    }

    public function isEmpty(): bool
    {
        return $this->texts->isEmpty() && $this->documents->isEmpty() && ! in_array($this->root->kind, [RunKind::Link, RunKind::Correct], true);
    }
}
