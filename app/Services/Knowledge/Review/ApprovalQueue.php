<?php

namespace App\Services\Knowledge\Review;

use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\Run;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything that waits for an administrator, in one place: the runs with a
 * step that needs confirming. What one mail or upload set off belongs
 * together, so it is one thing to look at: a mail with a document and three
 * statements counts once.
 */
class ApprovalQueue
{
    /**
     * Runs with a step that waits for the administrators.
     *
     * @return Builder<Run>
     */
    public function runs(RunStepType ...$steps): Builder
    {
        return Run::query()
            ->current()
            ->whereHas('steps', fn (Builder $query) => $query
                ->where('status', StepStatus::Waiting)
                ->when($steps !== [], fn (Builder $query) => $query->whereIn('step', $steps)));
    }

    /**
     * Documents processed and waiting to be published.
     *
     * @return Builder<Run>
     */
    public function documents(): Builder
    {
        return $this->runs(RunStepType::ConfirmPublish)->whereNotNull('document_version_id');
    }

    /**
     * Mails with a statement to decide on, or a sender's request about one.
     *
     * @return Builder<Run>
     */
    public function mails(): Builder
    {
        return $this->runs(RunStepType::ConfirmStatements, RunStepType::ConfirmSenderRequest)->whereNotNull('email_id');
    }

    /**
     * What the top bar counts: each mail or upload something of waits.
     */
    public function count(): int
    {
        return (int) $this->runs()->toBase()->selectRaw('count(distinct coalesce(root_id, id)) as waiting')->value('waiting');
    }
}
