<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\ConfirmationResolution;
use App\Enums\FactStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Jobs\Knowledge\RefreshEntitySummaries;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityQuestions;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\Review\DocumentReview;
use App\Services\Mail\Interpretation\StatementReview;
use App\Services\Runs\RunLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An administrator decides on everything a mail or upload brought, in one go:
 * all of it or nothing, and only what they saw. What is still being processed
 * is not touched, and follows later on the same page.
 */
class ContributionReview
{
    public function __construct(
        private readonly Contributions $contributions,
        private readonly ContributionPresenter $presenter,
        private readonly StatementReview $statements,
        private readonly DocumentReview $documents,
        private readonly FactSources $sources,
        private readonly FactWriter $facts,
        private readonly EntityQuestions $questions,
        private readonly RunLedger $ledger,
    ) {}

    /**
     * @param  array<string, string>  $seen  the fingerprints of what was on the page
     * @param  bool  $confirmed  leaving out whole documents, which cannot be undone
     * @return int how many facts went in
     */
    public function approve(Run $root, User $reviewer, array $seen, bool $confirmed = false): int
    {
        $written = [];
        $email = null;

        $added = DB::transaction(function () use ($root, $reviewer, $seen, $confirmed, &$written, &$email): int {
            [$contribution, $claims] = $this->open($root, $seen);
            $email = $contribution->email;

            if ($claims->questions->judging()) {
                throw ValidationException::withMessages(['open' => __('Howy is still judging again what you changed. Try again in a moment.')]);
            }

            if ($claims->questions->open($claims->claims)->isNotEmpty()) {
                throw ValidationException::withMessages(['open' => __('Choose for every name what it is.')]);
            }

            if ($claims->open()->isNotEmpty()) {
                throw ValidationException::withMessages(['open' => __('Choose for every conflict what holds.')]);
            }

            $leaving = $contribution->waitingDocuments()
                ->map(fn (Run $run): ?DocumentVersion => $run->documentVersion)
                ->filter(fn (?DocumentVersion $version): bool => $version !== null && ! $claims->goesIn($version) && ! $claims->documents[$version->id]['forced'])
                ->values();

            if ($leaving->isNotEmpty() && ! $confirmed) {
                throw ValidationException::withMessages(['confirmed' => __('Confirm that the document is left out. It is removed then.')]);
            }

            // What it is about first: what is approved is approved about that.
            $this->settleQuestions($contribution, $claims, $reviewer);

            $added = $claims->claims->filter(fn (Claim $claim): bool => $claim->goesIn() === true)->count();
            $out = $this->leftOut($contribution, $claims);

            // First what goes: what was only known from it stands on its own
            // after that, as the page showed.
            foreach ($leaving as $version) {
                $this->documents->reject($version, $reviewer);
            }

            // Then what the mail says, so a document that says it too finds
            // facts that count, and becomes one more source of them.
            $written = $this->decideText($contribution, $claims, $reviewer);

            foreach ($contribution->waitingDocuments() as $run) {
                $version = $run->documentVersion;

                if ($version !== null && $claims->goesIn($version)) {
                    $this->documents->approve($version, $reviewer, omit: $out[$version->id] ?? []);
                }
            }

            // An older version that gave way let go of what the mail says too.
            $written = [...$written, ...$this->decideText($contribution, $claims, $reviewer)];
            $this->settleRepeats($contribution, $claims, $reviewer);

            if ($contribution->waitsForNames()) {
                $this->ledger->resolve($contribution->root, RunStepType::ConfirmEntities, ConfirmationResolution::Approved, $reviewer, RunOutcome::Linked);
            }

            return $added;
        });

        if ($written !== [] && $email !== null) {
            $this->facts->embed($email, $written);
        }

        // One more thing the knowledge base knows.
        if ($email !== null) {
            RefreshKnowledgeProfile::dispatchOnCommit();
        }

        RefreshEntitySummaries::dispatchOnCommit();

        return $added;
    }

    /**
     * Create what is new and link what is about it, for what goes in: nothing
     * is created for something that is left out.
     */
    private function settleQuestions(Contribution $contribution, ContributionClaims $claims, User $reviewer): void
    {
        $going = $claims->claims
            ->filter(fn (Claim $claim): bool => $claim->goesIn() === true)
            ->flatMap(fn (Claim $claim): Collection => $claim->source->mentionTargets->pluck('entity_mention_id')->toBase())
            ->unique();

        $versions = $contribution->waitingDocuments()
            ->filter(fn (Run $run): bool => $run->documentVersion !== null && $claims->goesIn($run->documentVersion))
            ->pluck('document_version_id');

        foreach ($claims->questions->questions as $group) {
            $counts = $group->contains(fn (EntityMention $mention): bool => $going->contains($mention->id)
                || $mention->targets->contains(fn (EntityMentionTarget $target): bool => $versions->contains($target->document_version_id)));

            if ($counts || $contribution->waitsForNames()) {
                $this->questions->settle($group, $reviewer);
            }
        }
    }

    /**
     * Let in or keep out what the mail says, as far as it waits.
     *
     * @return list<KnowledgeFact> written just now, not embedded yet
     */
    private function decideText(Contribution $contribution, ContributionClaims $claims, User $reviewer): array
    {
        $written = [];

        foreach ($claims->in('text') as $claim) {
            $statement = $claim->source;

            if (! $statement instanceof Statement || ! $statement->refresh()->isPending()) {
                continue;
            }

            if ($claim->goesIn() !== true) {
                $this->statements->reject($statement, $reviewer);

                continue;
            }

            $written = [...$written, ...$this->statements->admit($statement, $reviewer)];
            $this->sameInDocuments($statement->refresh(), $contribution);
        }

        return $written;
    }

    /**
     * Keep all of it out.
     *
     * @param  array<string, string>  $seen
     */
    public function reject(Run $root, User $reviewer, array $seen): void
    {
        DB::transaction(function () use ($root, $reviewer, $seen): void {
            [$contribution, $claims] = $this->open($root, $seen);

            foreach ($contribution->waitingDocuments() as $run) {
                if ($run->documentVersion !== null) {
                    $this->documents->reject($run->documentVersion, $reviewer);
                }
            }

            // Also what came to wait because its document went.
            $pending = Statement::query()
                ->whereIn('run_id', $contribution->texts->pluck('id'))
                ->get()
                ->filter(fn (Statement $statement): bool => $statement->isPending());

            foreach ($pending as $statement) {
                $this->statements->reject($statement, $reviewer);
            }

            if ($contribution->waitsForNames()) {
                // Not about any of it: what is known stays as it was.
                EntityMentionTarget::query()->whereIn('entity_mention_id', $claims->questions->mentions()->pluck('id'))->delete();
                $this->ledger->resolve($contribution->root, RunStepType::ConfirmEntities, ConfirmationResolution::Rejected, $reviewer);
            }
        });
    }

    /**
     * The contribution as it is now, held for as long as this takes, and the
     * same as what was seen.
     *
     * @param  array<string, string>  $seen
     * @return array{0: Contribution, 1: ContributionClaims}
     */
    private function open(Run $root, array $seen): array
    {
        $contribution = $this->contributions->of($root);

        Run::query()
            ->whereKey($contribution->texts->concat($contribution->documents)->map(fn (Run $run): int => $run->rootKey())->push($root->id)->unique())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $contribution = $this->contributions->of($root->refresh());
        $claims = ContributionClaims::of($contribution);

        if (! $contribution->waits()) {
            throw ValidationException::withMessages(['seen' => __('Nothing of this waits for approval any more.')]);
        }

        $now = $this->presenter->seen($this->presenter->parts($contribution, $claims));
        ksort($now);
        ksort($seen);

        if ($now !== $seen) {
            throw ValidationException::withMessages(['seen' => __('Something changed since you opened this page. Nothing was decided: look it over first.')]);
        }

        return [$contribution, $claims];
    }

    /**
     * Per version, the proposed facts that do not go in: left out by
     * themselves or with their section, and what only repeats a claim that is
     * left out.
     *
     * @return array<int, list<int>>
     */
    private function leftOut(Contribution $contribution, ContributionClaims $claims): array
    {
        $out = [];

        foreach ($contribution->waitingDocuments() as $run) {
            $version = $run->documentVersion;

            if ($version === null || ! $claims->goesIn($version)) {
                continue;
            }

            // Kept with the version: these sections are not found either.
            $hashes = $claims->sectionsLeftOut($version);
            $version->update(['left_out' => $hashes === [] ? null : array_fill_keys($hashes, true)]);

            $out[$version->id] = array_map(intval(...), KnowledgeFact::query()
                ->where('document_version_id', $version->id)
                ->where('status', FactStatus::Proposed)
                ->whereIn('section_id', DocumentSection::query()->where('document_version_id', $version->id)->whereIn('content_hash', $hashes)->select('id'))
                ->pluck('id')
                ->all());
        }

        foreach ($claims->claims->filter(fn (Claim $claim): bool => $claim->goesIn() !== true) as $claim) {
            foreach ([$claim, ...$claim->also] as $item) {
                if ($item->source instanceof KnowledgeFact) {
                    $out[(int) $item->source->document_version_id][] = $item->source->id;
                }
            }
        }

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $out);
    }

    /**
     * A document says word for word what was just let in, of the same: one
     * more source of it, not a fact of its own.
     */
    private function sameInDocuments(Statement $statement, Contribution $contribution): void
    {
        if ($statement->fact_id === null) {
            return;
        }

        KnowledgeFact::query()
            ->whereIn('document_version_id', $contribution->waitingDocuments()->pluck('document_version_id'))
            ->where('status', FactStatus::Proposed)
            ->where('content_hash', $statement->content_hash)
            ->with(EntityScope::LOADS)
            ->get()
            ->filter(fn (KnowledgeFact $fact): bool => EntityScope::same($fact, $statement))
            ->each(fn (KnowledgeFact $fact) => $fact->update(['review_verdict' => 'duplicate', 'related_fact_id' => $statement->fact_id, 'review_choice' => null]));
    }

    /**
     * What the mail said that a document said too: the mail is one more source
     * of it when it went in, and left out with it when it did not.
     */
    private function settleRepeats(Contribution $contribution, ContributionClaims $claims, User $reviewer): void
    {
        foreach ($claims->repeated() as $repeat) {
            $statement = $repeat->source;

            if (! $statement instanceof Statement) {
                continue;
            }

            $statement->refresh();

            if ($statement->isPending()) {
                $this->statements->reject($statement, $reviewer);

                continue;
            }

            $known = $statement->existingFact;

            if ($known !== null && $contribution->email !== null && $this->sources->canConfirm($known)) {
                $this->sources->confirmByMail($known, $contribution->email);
            }
        }
    }
}
