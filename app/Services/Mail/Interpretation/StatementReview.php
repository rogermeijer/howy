<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\FactStatus;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\KnowledgeFact;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Actions\LearnStatements;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\Review\ClaimRelease;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A person decides on what a run would add to or change in the knowledge
 * base. Approving a new statement makes its proposed fact count; approving a
 * conflicting one replaces the fact it contradicts. Rejecting keeps it out.
 * The run waits until every one of its statements is decided on.
 */
class StatementReview
{
    public function __construct(
        private readonly FactWriter $facts,
        private readonly LearnStatements $learning,
        private readonly ClaimRelease $claims,
    ) {}

    public function approve(Statement $statement, User $reviewer): void
    {
        $written = $this->admit($statement, $reviewer);

        if ($written !== [] && $statement->run->email !== null) {
            $this->facts->embed($statement->run->email, $written);
        }

        // One more thing the knowledge base knows.
        RefreshKnowledgeProfile::dispatchOnCommit();
    }

    /**
     * Let a statement in, as part of something bigger: whoever does that
     * embeds what was written once it is committed, and has the profile
     * refreshed.
     *
     * @return list<KnowledgeFact> facts written just now, not embedded yet
     */
    public function admit(Statement $statement, User $reviewer): array
    {
        $written = [];

        $this->decide($statement, $reviewer, function (Statement $statement) use (&$written): array {
            $fact = $statement->fact;

            if ($fact !== null) {
                // Something approved meanwhile may have replaced it already.
                if ($fact->status === FactStatus::Proposed) {
                    $fact->update(['status' => FactStatus::Supplementary]);
                }
            } else {
                // A conflict, or a proposed fact that has gone since.
                $email = $statement->run->email ?? throw new InvalidArgumentException('What this statement was taken from is gone.');
                $written = $this->facts->write($email, [$statement], FactStatus::Supplementary, $email->received_at?->toDateString());
                $fact = $written[0];
            }

            // The fact it contradicts no longer holds: this one replaces it,
            // unless it turned out to be about something else.
            if (in_array($statement->verdict, [StatementVerdict::Conflict, StatementVerdict::Exception], true) && $statement->existingFact !== null && EntityScope::same($statement, $statement->existingFact)) {
                KnowledgeFact::query()
                    ->whereKey($statement->existing_fact_id)
                    ->where('status', '!=', FactStatus::Expired)
                    ->update([
                        'status' => FactStatus::Expired,
                        'valid_until' => now()->toDateString(),
                        'superseded_by_id' => $fact->id,
                    ]);
            }

            return ['fact_id' => $fact->id, 'review' => StatementReviewStatus::Approved];
        });

        return $written;
    }

    public function reject(Statement $statement, User $reviewer): void
    {
        $this->decide($statement, $reviewer, $this->rejection(...));
    }

    /**
     * The sender takes back a statement still waiting, from the page linked in
     * Saved! (04): rejected, by nobody in the account, and marked so.
     */
    public function rejectBySender(Statement $statement): void
    {
        $this->decide($statement, null, fn (Statement $statement): array => [...$this->rejection($statement), 'by_sender' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rejection(Statement $statement): array
    {
        if ($statement->fact_id !== null && $statement->fact?->status === FactStatus::Proposed) {
            $this->claims->release([$statement->fact_id]);
            KnowledgeFact::query()->whereKey($statement->fact_id)->where('status', FactStatus::Proposed)->delete();
        }

        return ['fact_id' => null, 'review' => StatementReviewStatus::Rejected];
    }

    /**
     * @param  callable(Statement): array<string, mixed>  $decision
     */
    private function decide(Statement $statement, ?User $reviewer, callable $decision): void
    {
        DB::transaction(function () use ($statement, $reviewer, $decision): void {
            $current = Statement::query()->with('run.email')->lockForUpdate()->findOrFail($statement->id);

            if (! $current->isPending() || $current->run->isAbandoned()) {
                throw new InvalidArgumentException('This statement is not waiting for review.');
            }

            $current->update([
                ...$decision($current),
                'reviewed_by_user_id' => $reviewer?->id,
                'reviewed_at' => now(),
            ]);

            $this->learning->settleConfirmation($current->run, $reviewer);
        });

        $statement->refresh();
    }
}
