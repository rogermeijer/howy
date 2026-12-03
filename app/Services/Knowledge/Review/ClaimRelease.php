<?php

namespace App\Services\Knowledge\Review;

use App\Enums\FactStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\KnowledgeFact;
use App\Models\Statement;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Runs\RunLedger;
use Illuminate\Support\Facades\DB;

/**
 * Proposed claims are turned down. What was held back because of one of them
 * stands on its own from then on: a claim that was "already known" from it
 * comes back as one that waits, and one that contradicted it contradicts
 * nothing any more. Otherwise turning down one source would quietly turn down
 * the other with it.
 */
class ClaimRelease
{
    public function __construct(
        private readonly FactWriter $facts,
        private readonly RunLedger $ledger,
    ) {}

    /**
     * @param  list<int>  $factIds  proposed facts that are about to go
     */
    public function release(array $factIds): void
    {
        if ($factIds === []) {
            return;
        }

        foreach (KnowledgeFact::query()->with(['relatedFact', ...EntityScope::LOADS])->whereKey($factIds)->get() as $fact) {
            // Still said somewhere else, word for word, of the same: known from there.
            $twin = KnowledgeFact::query()
                ->inScope(EntityScope::ids($fact))
                ->where('content_hash', $fact->content_hash)
                ->whereNotIn('status', FactStatus::gone())
                ->whereKeyNot($factIds)
                ->first();

            $this->releaseFacts($fact, $twin);
            $this->releaseStatements($fact, $twin);
        }
    }

    private function releaseFacts(KnowledgeFact $fact, ?KnowledgeFact $twin): void
    {
        $held = KnowledgeFact::query()
            ->where('related_fact_id', $fact->id)
            ->where('status', FactStatus::Proposed)
            ->whereIn('review_verdict', ['duplicate', 'conflict', 'exception'])
            ->get();

        foreach ($held as $claim) {
            if ($twin !== null && $twin->id !== $claim->id) {
                $claim->update(['related_fact_id' => $twin->id]);

                continue;
            }

            $inherits = $claim->review_verdict === 'duplicate' && $this->contradicted($fact) !== null;

            $claim->update([
                'review_verdict' => $inherits ? 'conflict' : 'new',
                'related_fact_id' => $inherits ? $fact->related_fact_id : null,
                'review_explanation' => $inherits ? $fact->review_explanation : null,
                'review_holds' => $inherits ? $fact->review_holds : null,
                'review_choice' => null,
            ]);
        }
    }

    private function releaseStatements(KnowledgeFact $fact, ?KnowledgeFact $twin): void
    {
        $held = Statement::query()
            ->with(['run.email', 'run.steps'])
            ->where('existing_fact_id', $fact->id)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('verdict', StatementVerdict::Duplicate)->whereNull('review'))
                ->orWhere(fn ($query) => $query->whereIn('verdict', [StatementVerdict::Conflict, StatementVerdict::Exception])->where('review', StatementReviewStatus::Pending)))
            ->whereHas('run', fn ($query) => $query->whereNull('superseded_at'))
            ->get();

        foreach ($held as $statement) {
            $email = $statement->run->email;

            if ($twin !== null) {
                $statement->update(['existing_fact_id' => $twin->id, 'existing_statement' => $twin->statement]);

                continue;
            }

            if ($email === null || $statement->run->isAbandoned()) {
                continue;
            }

            // An exception to a rule that goes is simply new; its fact is there.
            if ($statement->verdict === StatementVerdict::Exception) {
                $statement->update(['verdict' => StatementVerdict::New, 'existing_fact_id' => null, 'existing_statement' => null, 'explanation' => null]);

                continue;
            }

            $known = $statement->verdict === StatementVerdict::Duplicate ? $this->contradicted($fact) : null;
            $written = $known === null ? $this->facts->write($email, [$statement], FactStatus::Proposed, $email->received_at?->toDateString()) : [];

            $statement->update([
                'verdict' => $known === null ? StatementVerdict::New : StatementVerdict::Conflict,
                'fact_id' => $written[0]->id ?? null,
                'existing_fact_id' => $known?->id,
                'existing_statement' => $known?->statement,
                'explanation' => $known === null ? null : $fact->review_explanation,
                'holds' => $known === null ? null : $fact->review_holds,
                'review' => StatementReviewStatus::Pending,
            ]);

            if (in_array($statement->run->outcome, [RunOutcome::Duplicate, RunOutcome::NoAction], true)) {
                $statement->run->update(['outcome' => $known === null ? RunOutcome::Added : RunOutcome::Conflict]);
            }

            if ($statement->run->waitingStep(RunStepType::ConfirmStatements) === null) {
                $this->ledger->wait($statement->run, RunStepType::ConfirmStatements);
            }

            DB::afterCommit(fn () => $this->facts->embed($email, $written));
        }
    }

    /**
     * The fact this one contradicted, while that one still holds.
     */
    private function contradicted(KnowledgeFact $fact): ?KnowledgeFact
    {
        $known = $fact->review_verdict === 'conflict' ? $fact->relatedFact : null;

        return $known === null || in_array($known->status, FactStatus::gone(), true) ? null : $known;
    }
}
