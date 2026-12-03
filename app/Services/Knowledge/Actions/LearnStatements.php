<?php

namespace App\Services\Knowledge\Actions;

use App\Enums\ConfirmationResolution;
use App\Enums\FactStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Review\ClaimRelease;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Knowledge\Search\FactHit;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\SearchQuery;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Holds the statements of a run against what the knowledge base knows and
 * proposes what is new: kept and embedded, but not searched until someone
 * approves it. It knows nothing of where the statements came from beyond the
 * source its facts are cited from.
 *
 * Run again, it takes the place of the run before it all at once: what that
 * one proposed and nobody decided on goes, what someone did decide stays
 * decided.
 *
 * @phpstan-type Judged array{verdict: StatementVerdict, fact: KnowledgeFact|null, existing: KnowledgeFact|null, explanation: string|null, holds?: 'new'|'known'|null}
 */
class LearnStatements
{
    public function __construct(
        private readonly KnowledgeSearch $search,
        private readonly FactReconciler $reconciler,
        private readonly FactWriter $facts,
        private readonly RunLedger $ledger,
        private readonly RunRecorder $steps,
        private readonly ClaimRelease $claims,
    ) {}

    /**
     * @param  Model  $source  what the statements were taken from, to cite
     * @param  string|null  $validFrom  from when they hold, unless they say
     * @param  Collection<int, Statement>  $decided  what people decided before on the same claims
     */
    public function learn(Run $run, Model $source, string $locale, ?string $validFrom, Collection $decided): RunOutcome
    {
        if ($run->outcome !== null) {
            return $run->outcome;
        }

        $statements = $run->statements()->with(['corrects', ...EntityScope::LOADS])->get();
        $judged = [];

        $this->steps->run($run, RunStepType::Check, function () use ($statements, $source, $locale, &$judged): array {
            $judged = $this->judge($statements, $source, $locale);

            return array_count_values(array_map(fn (array $item): string => $item['verdict']->value, $judged));
        });

        $outcome = RunOutcome::NoAction;
        $written = [];

        $this->steps->run($run, RunStepType::Propose, function () use ($run, $source, $statements, $judged, $validFrom, $decided, &$outcome, &$written): array {
            DB::transaction(function () use ($run, $source, $statements, $judged, $validFrom, $decided, &$outcome, &$written): void {
                $this->replacePrevious($run, $source);
                $written = $this->settle($statements, $judged, $source, $validFrom, $decided);

                $outcome = match (true) {
                    $statements->contains('verdict', StatementVerdict::Conflict) => RunOutcome::Conflict,
                    $statements->contains(fn (Statement $statement): bool => $statement->verdict?->adds() === true) => RunOutcome::Added,
                    default => RunOutcome::Duplicate,
                };

                $run->update(['outcome' => $outcome]);

                if ($statements->contains(fn (Statement $statement): bool => $statement->isPending())) {
                    $this->steps->wait($run, RunStepType::ConfirmStatements);
                }

                if ($statements->contains(fn (Statement $statement): bool => $statement->hasOpenRequest())) {
                    $this->steps->wait($run, RunStepType::ConfirmSenderRequest);
                }
            });

            return ['proposed' => count($written)];
        });

        $this->facts->embed($source, $written);

        return $outcome;
    }

    /**
     * A name in them turned out to mean something else: held against what is
     * known of that, and proposed as it comes out now. What nobody can decide
     * on any more is left alone, and a choice made about it goes.
     *
     * @param  Collection<int, Statement>  $statements
     */
    public function judgeAgain(Run $run, Collection $statements): void
    {
        $email = $run->email;

        if ($email === null) {
            return;
        }

        $statements->load(['corrects', ...EntityScope::LOADS]);
        $judged = $this->judge($statements, $email, KnowledgeLanguage::locale()->value);
        $written = [];

        DB::transaction(function () use ($run, $email, $statements, $judged, &$written): void {
            foreach ($statements as $statement) {
                $judgement = $judged[$statement->id];
                $proposed = $statement->fact?->status === FactStatus::Proposed ? $statement->fact : null;

                $statement->update([
                    'verdict' => $judgement['verdict'],
                    'existing_fact_id' => $judgement['existing']?->id,
                    'existing_statement' => $judgement['existing']?->statement,
                    'explanation' => filled($judgement['explanation']) ? $judgement['explanation'] : null,
                    'holds' => $judgement['holds'] ?? null,
                    'choice' => null,
                    'review' => $judgement['verdict'] === StatementVerdict::Duplicate ? null : StatementReviewStatus::Pending,
                ]);

                if ($judgement['verdict']->adds()) {
                    if ($proposed === null) {
                        $fact = $this->facts->write($email, [$statement], FactStatus::Proposed, $email->received_at?->toDateString())[0];
                        $statement->update(['fact_id' => $fact->id]);
                        $written[] = $fact;
                    }
                } elseif ($proposed !== null) {
                    // What was only known from it, or held against it, stands on its own.
                    $this->claims->release([$proposed->id]);
                    $statement->update(['fact_id' => null]);
                    $proposed->delete();
                }
            }

            $this->settleConfirmation($run);
        });

        $this->facts->embed($email, $written);
    }

    /**
     * What an earlier run of the same source proposed makes way, with its run.
     */
    private function replacePrevious(Run $run, Model $source): void
    {
        $previous = Run::query()
            ->where('kind', $run->kind)
            ->where('email_id', $run->email_id)
            ->whereNotNull('email_id')
            ->whereNull('superseded_at')
            ->where('id', '<', $run->id)
            ->get();

        foreach ($previous as $item) {
            $this->withdraw($item);
        }

        KnowledgeFact::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', FactStatus::Proposed)
            ->delete();
    }

    /**
     * A run whose proposals no longer count: those nobody decided on go.
     */
    public function withdraw(Run $run): void
    {
        $facts = $run->statements()->where('review', StatementReviewStatus::Pending)->pluck('fact_id')->filter();

        KnowledgeFact::query()->whereKey($facts)->where('status', FactStatus::Proposed)->delete();
        $this->ledger->supersede($run);
    }

    /**
     * @param  Collection<int, Statement>  $statements
     * @return array<int, Judged> by statement id
     */
    private function judge(Collection $statements, Model $source, string $locale): array
    {
        $judged = [];
        $open = [];

        // What this source proposed before makes way for what is judged here,
        // and so does what a statement corrects: neither is known.
        $passing = $this->passing($statements, $source);

        // One call embeds them all, instead of one per statement as it is looked up.
        $this->search->prepare(array_values($statements->pluck('statement')->all()));

        foreach ($statements->values() as $index => $statement) {
            $about = EntityScope::names($statement);

            $known = KnowledgeFact::query()
                ->inScope(array_keys($about))
                ->where('content_hash', $statement->content_hash)
                ->whereNotIn('status', FactStatus::gone())
                ->whereKeyNot($passing)
                ->orderByRaw('case when source_type = ? and source_id = ? then 0 else 1 end', [$source->getMorphClass(), $source->getKey()])
                ->first();

            if ($known !== null) {
                // Ours from an earlier run, and let in: still new, not a duplicate.
                $ours = $known->source_type === $source->getMorphClass() && $known->source_id === $source->getKey();
                $judged[$statement->id] = $ours
                    ? ['verdict' => StatementVerdict::New, 'fact' => $known, 'existing' => null, 'explanation' => null]
                    : ['verdict' => StatementVerdict::Duplicate, 'fact' => null, 'existing' => $known, 'explanation' => null];

                continue;
            }

            $candidates = $this->candidates($statement, $passing);

            if ($candidates === []) {
                $judged[$statement->id] = ['verdict' => StatementVerdict::New, 'fact' => null, 'existing' => null, 'explanation' => null];

                continue;
            }

            $open['N'.($index + 1)] = [
                'statement' => $statement->statement,
                'valid_from' => $statement->valid_from?->toDateString(),
                'candidates' => $candidates,
                'about' => $about,
            ];
        }

        if ($open !== []) {
            foreach ($this->reconciler->check($open, $locale, $source, 'mail_conflicts') as $id => $judgement) {
                $judged[$statements->values()[(int) substr($id, 1) - 1]->id] = [
                    'verdict' => StatementVerdict::from($judgement['verdict']),
                    'fact' => null,
                    'existing' => $judgement['existing'],
                    'explanation' => $judgement['explanation'],
                    'holds' => $judgement['holds'],
                ];
            }
        }

        return $judged;
    }

    /**
     * Facts that will not be there once this run has settled.
     *
     * @param  Collection<int, Statement>  $statements
     * @return list<int>
     */
    private function passing(Collection $statements, Model $source): array
    {
        $own = KnowledgeFact::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', FactStatus::Proposed)
            ->pluck('id');

        $corrected = $statements
            ->map(fn (Statement $statement): ?int => $statement->corrects?->isPending() === true ? $statement->corrects->fact_id : null)
            ->filter();

        return array_values(array_unique(array_map(intval(...), [...$own->all(), ...$corrected->all()])));
    }

    /**
     * The facts most like a statement, as the conflict check's comparison set:
     * published, and pending in another mail or document, so the same claim
     * is not proposed twice. Those about the same come first, then the rules
     * of the whole organisation. A fact it corrects is always one of them.
     *
     * @param  list<int>  $passing
     * @return list<KnowledgeFact>
     */
    private function candidates(Statement $statement, array $passing): array
    {
        $about = EntityScope::ids($statement);
        $hits = [];

        foreach ($about === [] ? [[]] : [$about, []] as $scope) {
            $hits = [...$hits, ...array_filter(
                $this->search->search(new SearchQuery(
                    $statement->statement,
                    factStatuses: [...FactStatus::live(), FactStatus::Proposed],
                    maxTokens: 500,
                    // Statements and facts are in the knowledge base's language.
                    language: KnowledgeLanguage::searchConfiguration(),
                    entityIds: $scope,
                    companyWide: $scope === [],
                ))->facts,
                fn (FactHit $hit): bool => ! in_array($hit->id, $passing, true),
            )];
        }

        $ids = array_map(fn (FactHit $hit): int => $hit->id, array_slice($hits, 0, (int) config('knowledge.mail.conflict_candidates')));
        $corrected = $statement->corrects?->fact_id;

        if ($corrected !== null && ! in_array($corrected, $passing, true)) {
            $ids = [$corrected, ...array_diff($ids, [$corrected])];
        }

        if ($ids === []) {
            return [];
        }

        $facts = KnowledgeFact::query()->with(EntityScope::LOADS)->whereKey($ids)->whereNotIn('status', FactStatus::gone())->get()->keyBy('id');

        return array_values(array_filter(array_map(fn (int $id): ?KnowledgeFact => $facts->get($id), $ids)));
    }

    /**
     * @param  Collection<int, Statement>  $statements
     * @param  array<int, Judged>  $judged
     * @param  Collection<int, Statement>  $decided
     * @return list<KnowledgeFact> the facts proposed
     */
    private function settle(Collection $statements, array $judged, Model $source, ?string $validFrom, Collection $decided): array
    {
        foreach ($statements as $statement) {
            $judgement = $judged[$statement->id];
            $earlier = $decided->firstWhere('content_hash', $statement->content_hash);

            $statement->fill([
                'verdict' => $judgement['verdict'],
                'fact_id' => $judgement['fact']?->id,
                'existing_fact_id' => $judgement['existing']?->id,
                'existing_statement' => $judgement['existing']?->statement,
                'explanation' => filled($judgement['explanation']) ? $judgement['explanation'] : null,
                'holds' => $judgement['holds'] ?? null,
                // What would change the knowledge base waits for a person.
                'review' => $judgement['verdict'] === StatementVerdict::Duplicate ? null : StatementReviewStatus::Pending,
            ]);

            $this->keepDecision($statement, $earlier);
            $statement->save();
        }

        $new = $statements->filter(fn (Statement $statement): bool => $statement->verdict?->adds() === true && $statement->fact_id === null && $statement->isPending());
        $facts = $this->facts->write($source, array_values($new->all()), FactStatus::Proposed, $validFrom);

        foreach ($new->values() as $index => $statement) {
            $statement->update(['fact_id' => $facts[$index]->id]);
        }

        foreach ($statements as $statement) {
            $this->takeOver($statement);
        }

        return $facts;
    }

    /**
     * A claim decided on before stays decided: it is not asked again, nor
     * proposed again after it was turned down.
     */
    private function keepDecision(Statement $statement, ?Statement $earlier): void
    {
        if ($earlier === null || $statement->review === null) {
            return;
        }

        if (in_array($earlier->review, [StatementReviewStatus::Approved, StatementReviewStatus::Rejected], true)) {
            // Let in, but its fact has gone since: that is decided anew.
            if ($earlier->review === StatementReviewStatus::Approved && $statement->fact_id === null) {
                return;
            }

            $statement->fill([
                'review' => $earlier->review,
                'reviewed_by_user_id' => $earlier->reviewed_by_user_id,
                'reviewed_at' => $earlier->reviewed_at,
                'by_sender' => $earlier->by_sender,
            ]);
        }

        // A sender's request is about their own mail.
        if ($earlier->run->email_id === $statement->run->email_id) {
            $statement->fill($earlier->only(['sender_choice', 'sender_correction', 'sender_requested_at', 'sender_handled_at']));
        }
    }

    /**
     * It corrects a statement of the thread nobody decided on yet: that one
     * makes way, so one claim is asked about once, as it last was made.
     */
    private function takeOver(Statement $statement): void
    {
        $corrected = $statement->corrects?->refresh();

        if ($corrected === null || ! $corrected->isPending()) {
            return;
        }

        $fact = $corrected->fact_id;
        $corrected->update(['review' => StatementReviewStatus::Replaced, 'replaced_by_id' => $statement->id, 'fact_id' => null]);
        KnowledgeFact::query()->whereKey($fact)->where('status', FactStatus::Proposed)->delete();

        $this->settleConfirmation($corrected->run);
    }

    /**
     * Once nothing in a run waits any more, neither does the run.
     */
    public function settleConfirmation(Run $run, ?User $by = null): void
    {
        $statements = $run->statements()->get();

        if ($statements->contains(fn (Statement $statement): bool => $statement->isPending())) {
            return;
        }

        $reviews = $statements->pluck('review');
        $approved = $reviews->contains(StatementReviewStatus::Approved);
        $rejected = $reviews->contains(StatementReviewStatus::Rejected);

        $this->ledger->resolve(
            $run,
            RunStepType::ConfirmStatements,
            match (true) {
                $approved && $rejected => ConfirmationResolution::Mixed,
                $approved => ConfirmationResolution::Approved,
                $rejected => ConfirmationResolution::Rejected,
                default => ConfirmationResolution::Withdrawn,
            },
            $by,
            outcome: match (true) {
                $approved => RunOutcome::Published,
                $rejected => RunOutcome::Rejected,
                default => RunOutcome::Replaced,
            },
        );
    }
}
