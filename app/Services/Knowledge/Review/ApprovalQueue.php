<?php

namespace App\Services\Knowledge\Review;

use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\Run;
use App\Services\Knowledge\Review\Contribution\Contribution;
use App\Services\Knowledge\Review\Contribution\Contributions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Everything that waits for an administrator, in one place: the runs with a
 * step that needs confirming. What one mail or upload set off belongs
 * together, so it is one thing to look at: a mail with a document and three
 * statements counts once.
 */
class ApprovalQueue
{
    public function __construct(private readonly Contributions $contributions) {}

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
     * Each mail or upload something of waits.
     *
     * @return Collection<int, Contribution>
     */
    public function contributions(): Collection
    {
        return $this->contributions->among($this->runs()->with(['root.email.readRun', 'email.readRun', 'documentVersion.currentRun'])->get()->toBase());
    }

    /**
     * What the top bar counts: each mail or upload something of waits. A mail
     * read again is one mail, also while its earlier statements still wait.
     */
    public function count(): int
    {
        return $this->runs()
            ->with('root:id,email_id')
            ->get(['id', 'root_id', 'email_id'])
            ->map(function (Run $run): string {
                $email = $run->email_id ?? $run->root?->email_id;

                return $email !== null ? 'mail '.$email : 'run '.$run->rootKey();
            })
            ->unique()
            ->count();
    }
}
