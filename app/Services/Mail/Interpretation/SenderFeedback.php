<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\ConfirmationResolution;
use App\Enums\RunStepType;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Runs\RunLedger;
use Illuminate\Support\Facades\DB;

/**
 * What a sender asks to change about what Howy took from their mail, from the
 * page linked in Saved! (04): take a statement back, or say it is not right,
 * with a correction.
 *
 * A statement still waiting for approval is turned down at once, as by the
 * sender. One already in the knowledge base cannot be taken back by them: the
 * request waits for an admin, who sees it on the mail and in the approvals,
 * and marks it done. A correction waits for an admin either way, since it
 * may be what the knowledge base should say instead. While a request waits, so
 * does the run the statement is from.
 */
class SenderFeedback
{
    public function __construct(
        private readonly StatementReview $review,
        private readonly RunLedger $ledger,
    ) {}

    /**
     * @param  array<int, array{choice: 'withdraw'|'correct', correction: string|null}>  $requests  by statement id
     */
    public function record(Run $run, array $requests): void
    {
        DB::transaction(function () use ($run, $requests): void {
            // Only what this mail's own run took from it.
            foreach ($run->statements()->whereKey(array_keys($requests))->get() as $statement) {
                if ($statement->verdict !== StatementVerdict::New || ! in_array($statement->review, [StatementReviewStatus::Pending, StatementReviewStatus::Approved], true)) {
                    continue;
                }

                $request = $requests[$statement->id];
                $waiting = $statement->isPending();

                if ($waiting) {
                    $this->review->rejectBySender($statement);
                }

                // The latest request about a statement replaces an earlier one.
                $statement->update([
                    'sender_choice' => $request['choice'],
                    'sender_correction' => $request['correction'],
                    'sender_requested_at' => now(),
                    // Taken back before it counted: nothing left for an admin.
                    'sender_handled_at' => $waiting && $request['choice'] === 'withdraw' ? now() : null,
                ]);
            }

            if ($this->open($run) && $run->refresh()->waitingStep(RunStepType::ConfirmSenderRequest) === null) {
                $this->ledger->wait($run, RunStepType::ConfirmSenderRequest);
            }
        });
    }

    /**
     * An admin dealt with the sender's request about a statement.
     */
    public function handle(Statement $statement, User $by): void
    {
        DB::transaction(function () use ($statement, $by): void {
            if ($statement->hasOpenRequest()) {
                $statement->update(['sender_handled_at' => now()]);
            }

            if (! $this->open($statement->run)) {
                $this->ledger->resolve($statement->run, RunStepType::ConfirmSenderRequest, ConfirmationResolution::Handled, $by);
            }
        });
    }

    private function open(Run $run): bool
    {
        return $run->statements()->get()->contains(fn (Statement $statement): bool => $statement->hasOpenRequest());
    }
}
