<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\FactStatus;
use App\Enums\KnowledgeFit;
use App\Enums\StatementVerdict;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Knowledge\Entities\EntityScope;
use Illuminate\Support\Collection;

/**
 * Works out, for a contribution, what each claim comes to: what Howy suggests,
 * what was chosen, and how the claims bear on each other. The page shows this
 * and approving acts on it, so what is approved is what was shown.
 */
class ContributionClaims
{
    /** @var Collection<string, Claim> every claim that is decided on, by key */
    public Collection $claims;

    /** @var Collection<int, Claim> claims that are said by another one already: by the proposed fact they are */
    private Collection $repeats;

    /** @var array<int, array{suggestion: string, choice: string|null, decision: string, reason: string|null, forced: bool}> by version id */
    public array $documents = [];

    /** @var array<int, array<string, array{suggestion: string, choice: string|null, decision: string, reason: string|null}>> by version id and section hash */
    public array $sections = [];

    private function __construct(
        private readonly Contribution $contribution,
        private readonly SectionEnrichment $enrichment,
        public readonly ContributionQuestions $questions,
    ) {
        $this->claims = collect();
        $this->repeats = collect();
    }

    public static function of(Contribution $contribution): self
    {
        $claims = new self($contribution, app(SectionEnrichment::class), ContributionQuestions::of($contribution));
        $claims->decideDocuments();
        $claims->collect();
        $claims->relate();

        return $claims;
    }

    /**
     * @return Collection<string, Claim>
     */
    public function in(string|int $part): Collection
    {
        return $this->claims->filter(fn (Claim $claim): bool => $claim->part === $part);
    }

    /**
     * Claims that contradict the same known fact, together: one choice.
     *
     * @return Collection<int, Collection<int, Claim>> by the known fact
     */
    public function conflicts(): Collection
    {
        return $this->claims
            ->filter(fn (Claim $claim): bool => $claim->isConflict() && ! $claim->forced)
            ->groupBy(fn (Claim $claim): int => (int) $claim->known?->id)
            ->map(fn (Collection $group): Collection => $group->values()->toBase())
            ->toBase();
    }

    /**
     * Claims someone still has to choose about.
     *
     * @return Collection<string, Claim>
     */
    public function open(): Collection
    {
        return $this->claims->filter(fn (Claim $claim): bool => $claim->goesIn() === null);
    }

    /**
     * Claims of the mail that were said by a document that goes in: the mail
     * is one more source of them.
     *
     * @return Collection<int, Claim>
     */
    public function repeated(): Collection
    {
        return $this->repeats;
    }

    public function goesIn(DocumentVersion $version): bool
    {
        return ($this->documents[$version->id]['decision'] ?? Claim::ADD) === Claim::ADD;
    }

    /**
     * @return list<string> content hashes of the sections left out
     */
    public function sectionsLeftOut(DocumentVersion $version): array
    {
        return array_map(strval(...), array_keys(array_filter(
            $this->sections[$version->id] ?? [],
            fn (array $section): bool => $section['decision'] === Claim::OMIT,
        )));
    }

    private function decideDocuments(): void
    {
        $newest = [];

        // The newest version of a document comes first (Contribution).
        foreach ($this->contribution->waitingDocuments() as $run) {
            /** @var DocumentVersion $version */
            $version = $run->documentVersion;
            // Whose it is decides whether it belongs: what is about a client
            // does, whatever it was held against.
            $outside = $this->questions->outside($version);
            // Set aside as a whole: a new version of it is left out too, unless someone takes it back in.
            $ignored = $version->document->isIgnored();
            $misfit = $ignored || $outside !== null || ($version->knowledgeFit() === KnowledgeFit::Misfit && ! $this->questions->tied($version));
            $newer = $newest[$version->document_id] ?? null;
            $choice = in_array($version->review_choice, [Claim::ADD, Claim::OMIT], true) ? $version->review_choice : null;
            $forced = $newer !== null;

            $this->documents[$version->id] = [
                'suggestion' => $misfit || $forced ? Claim::OMIT : Claim::ADD,
                'choice' => $choice,
                'decision' => $forced ? Claim::OMIT : ($choice ?? ($misfit ? Claim::OMIT : Claim::ADD)),
                'reason' => match (true) {
                    $forced => (string) __('Version :version of it came along. Only the newest one can go in.', ['version' => $newer]),
                    $ignored => (string) __(':name said this document does not belong here, so it is ignored. Approving this version takes it back in.', ['name' => $version->document->ignoredBy->name ?? __('Someone')]),
                    $outside !== null => $outside->reason ?? ($version->fit['reason'] ?? null),
                    $misfit => $version->fit['reason'] ?? null,
                    default => null,
                },
                'forced' => $forced,
            ];

            if ($this->documents[$version->id]['decision'] === Claim::ADD) {
                $newest[$version->document_id] = $version->version_number;
            }

            $this->decideSections($version);
        }
    }

    private function decideSections(DocumentVersion $version): void
    {
        // Taken in on purpose, a document that does not belong is not left out
        // again by its sections.
        $unfitting = $version->knowledgeFit() === KnowledgeFit::Misfit || $this->questions->tied($version) ? [] : ($version->fit['hashes'] ?? []);
        $before = $version->previous()?->leftOutHashes() ?? [];
        $choices = $version->left_out ?? [];
        $this->sections[$version->id] = [];

        foreach (DocumentSection::query()->where('document_version_id', $version->id)->pluck('content_hash')->unique() as $hash) {
            $reason = match (true) {
                in_array($hash, $before, true) => (string) __('It was left out of the previous version.'),
                in_array($hash, $unfitting, true) => (string) __('It does not seem to belong in this knowledge base.'),
                default => null,
            };
            $choice = isset($choices[$hash]) ? ($choices[$hash] ? Claim::OMIT : Claim::ADD) : null;
            $suggestion = $reason === null ? Claim::ADD : Claim::OMIT;

            $this->sections[$version->id][$hash] = ['suggestion' => $suggestion, 'choice' => $choice, 'decision' => $choice ?? $suggestion, 'reason' => $reason];
        }

        // Not saved here: what carries over and what expires goes by it.
        $version->left_out = array_fill_keys($this->sectionsLeftOut($version), true);
    }

    /**
     * Every claim, and which of them only repeat another.
     */
    private function collect(): void
    {
        $statements = $this->contribution->waitingTexts()->flatMap(fn (Run $run): Collection => $run->statements->toBase());
        $duplicates = $this->contribution->texts->flatMap(fn (Run $run): Collection => $run->statements->toBase())
            ->filter(fn (Statement $statement): bool => $statement->verdict === StatementVerdict::Duplicate && $statement->review === null && $statement->existing_fact_id !== null);
        $facts = $this->facts();

        foreach ($statements->filter(fn (Statement $statement): bool => $statement->isPending()) as $statement) {
            $this->add($this->fromStatement($statement));
        }

        foreach ($facts->where('review_verdict', '!=', 'duplicate') as $fact) {
            $this->add($this->fromFact($fact));
        }

        // Said already by a claim above, unless that one goes out with its
        // document: then it stands on its own, and takes over what that one
        // contradicted.
        foreach ([...$duplicates, ...$facts->where('review_verdict', 'duplicate')] as $source) {
            $relatedId = $source instanceof Statement ? $source->existing_fact_id : $source->related_fact_id;
            $owner = $this->owner($relatedId);
            $repeat = new Claim($source, $source instanceof Statement ? 'text' : (int) $source->document_version_id);

            // Said of something else, it stands on its own.
            if ($source instanceof KnowledgeFact && $source->relatedFact !== null && ! EntityScope::same($source, $source->relatedFact)) {
                $this->add($this->fromFact($source));

                continue;
            }

            if ($owner === null) {
                // Known from outside the contribution, or not known any more.
                if ($source instanceof KnowledgeFact && $this->gone($source->relatedFact)) {
                    $this->add($this->fromFact($source));
                }

                continue;
            }

            if (is_int($owner->part) && ($this->documents[$owner->part]['decision'] ?? Claim::ADD) === Claim::OMIT) {
                $claim = $source instanceof Statement ? $this->fromStatement($source) : $this->fromFact($source);
                $claim->known = $owner->known;
                $claim->explanation = $owner->explanation;
                $claim->holds = $owner->holds;
                $this->add($claim);

                continue;
            }

            $owner->also[] = $repeat;
            $this->repeats->push($repeat);
        }

        // What goes out with its document is not decided on by itself.
        $this->claims = $this->claims->filter(fn (Claim $claim): bool => ! is_int($claim->part) || ($this->documents[$claim->part]['decision'] ?? Claim::ADD) === Claim::ADD);
    }

    /**
     * What the claims have to do with each other.
     */
    private function relate(): void
    {
        foreach ($this->claims as $claim) {
            // An exception to a rule that does not go in is one to nothing.
            if ($claim->rule !== null && ($this->owner($claim->rule->id)?->goesIn() === false || ($claim->rule->status === FactStatus::Proposed && $this->leftOutWithDocument($claim->rule)))) {
                $claim->rule = null;
                $claim->explanation = null;
            }

            $rival = $claim->known === null ? null : $this->owner($claim->known->id);

            if ($rival === null || $rival === $claim) {
                // It contradicts a claim that went out with its document.
                if ($claim->known !== null && $claim->known->status === FactStatus::Proposed && $this->leftOutWithDocument($claim->known)) {
                    $claim->known = null;
                }

                continue;
            }

            // They contradict each other: one card says it.
            if ($rival->rival === $claim) {
                $claim->known = null;
                $claim->hidden = true;

                continue;
            }

            // The other one is left out by itself: nothing to contradict.
            if ($rival->forced || $rival->choice() === Claim::OMIT) {
                $claim->known = null;

                continue;
            }

            $claim->rival = $rival;
            $rival->hidden = ! $rival->isConflict();
        }

        // One choice for what contradicts the same fact: what one of them has
        // and the others do not counts for all.
        foreach ($this->conflicts() as $group) {
            $chosen = $group->map(fn (Claim $claim): ?string => $claim->choice())->filter()->first();
            $group->each(function (Claim $claim) use ($chosen): void {
                $claim->adopted = $chosen;
            });

            $suggestions = $group->map(fn (Claim $claim): ?string => $claim->suggestion())->unique();

            if ($suggestions->count() > 1) {
                $group->each(function (Claim $claim): void {
                    $claim->holds = null;
                    $claim->reason = null;
                });
            }
        }

        // Of two claims of one contribution only one can hold.
        foreach ($this->claims as $claim) {
            if ($claim->rival !== null && $claim->goesIn() === true) {
                $claim->rival->forced = true;
            }
        }
    }

    private function add(Claim $claim): void
    {
        $this->claims->put($claim->key(), $claim);
    }

    private function fromStatement(Statement $statement): Claim
    {
        $claim = new Claim($statement, 'text');
        $claim->reason = $statement->flag ?? $this->outside($statement);

        if (in_array($statement->verdict, [StatementVerdict::Conflict, StatementVerdict::Exception], true)) {
            $this->hold($claim, $statement->existingFact, $statement->verdict === StatementVerdict::Exception, $statement->explanation, $statement->holds);
        }

        // Something approved since took its place.
        if ($statement->fact?->status === FactStatus::Expired) {
            $claim->forced = true;
            $claim->reason = (string) __('Something approved since then replaced it.');
        }

        return $claim;
    }

    private function fromFact(KnowledgeFact $fact): Claim
    {
        $claim = new Claim($fact, (int) $fact->document_version_id);
        $claim->reason = $this->outside($fact);

        if (in_array($fact->review_verdict, ['conflict', 'exception'], true)) {
            $this->hold($claim, $fact->relatedFact, $fact->review_verdict === 'exception', $fact->review_explanation, $fact->review_holds);
        }

        $section = $this->sections[(int) $fact->document_version_id][(string) $fact->section?->content_hash] ?? null;

        if ($section !== null && $section['decision'] === Claim::OMIT) {
            $claim->forced = true;
        }

        return $claim;
    }

    /**
     * Against what it was held against, as the two are about something now: a
     * contradiction of what is about the same, an exception to a rule of the
     * whole organisation, and nothing to anything else.
     *
     * @param  bool  $exception  it was judged to be one; a contradiction's explanation says which side holds
     * @param  'new'|'known'|null  $holds
     */
    private function hold(Claim $claim, ?KnowledgeFact $known, bool $exception, ?string $explanation, ?string $holds): void
    {
        if ($known === null || $this->gone($known)) {
            return;
        }

        if (EntityScope::same($claim->source, $known)) {
            $claim->known = $known;
            $claim->explanation = $explanation;
            $claim->holds = $holds;
        } elseif (EntityScope::excepts($claim->source, $known)) {
            $claim->rule = $known;
            $claim->explanation = $exception ? $explanation : null;
        }
    }

    private function outside(Statement|KnowledgeFact $claim): ?string
    {
        $mention = $this->questions->claimOutside($claim);

        return $mention === null ? null : (string) __('It is about :name, which does not belong here.', ['name' => $mention->mention]);
    }

    /**
     * Proposed facts of the documents that wait; what a changed section says
     * word for word as before carries on and is not decided on.
     *
     * @return Collection<int, KnowledgeFact>
     */
    private function facts(): Collection
    {
        $facts = collect();

        foreach ($this->contribution->waitingDocuments() as $run) {
            /** @var DocumentVersion $version */
            $version = $run->documentVersion;
            $repeats = array_map(fn (array $carried): int => $carried['proposed']->id, array_values($this->enrichment->carried($version)));

            $facts = $facts->concat(KnowledgeFact::query()
                ->with(['section:id,heading_path,ordinal,content_hash', 'relatedFact.document', 'relatedFact.version', ...EntityScope::LOADS, ...array_map(fn (string $load): string => 'relatedFact.'.$load, EntityScope::LOADS)])
                ->where('document_version_id', $version->id)
                ->where('status', FactStatus::Proposed)
                ->whereKeyNot($repeats)
                ->orderBy('id')
                ->get()
                ->sortBy(fn (KnowledgeFact $fact): array => [$fact->section->ordinal ?? PHP_INT_MAX, $fact->id]));
        }

        return $facts->values();
    }

    private function owner(?int $factId): ?Claim
    {
        return $factId === null ? null : $this->claims->first(fn (Claim $claim): bool => $claim->factId() === $factId);
    }

    private function leftOutWithDocument(KnowledgeFact $fact): bool
    {
        return ($this->documents[(int) $fact->document_version_id]['decision'] ?? Claim::ADD) === Claim::OMIT;
    }

    private function gone(?KnowledgeFact $fact): bool
    {
        return $fact === null || in_array($fact->status, FactStatus::gone(), true);
    }
}
