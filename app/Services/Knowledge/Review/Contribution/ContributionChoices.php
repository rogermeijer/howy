<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\AccountTopic;
use App\Enums\MentionAnswer;
use App\Events\AccountChanged;
use App\Models\DocumentVersion;
use App\Models\Entity;
use App\Models\EntityMention;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityQuestions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What someone chooses on a check page, kept as they go: nothing is approved
 * by it, and it can be left and picked up later.
 *
 * Keys name what is on the page: s12 a statement, f34 a fact of a document,
 * k56 a known fact that is contradicted, d7 a document and h7:{hash} a section
 * of it. Only what is on the page can be chosen about.
 */
class ContributionChoices
{
    public function __construct(
        private readonly Contributions $contributions,
        private readonly ContributionPresenter $presenter,
        private readonly EntityQuestions $questions,
    ) {}

    /**
     * @param  list<array{key: string, choice: string|null}>  $choices
     * @param  array<string, string>  $seen
     */
    public function save(Run $root, array $choices, array $seen): void
    {
        DB::transaction(function () use ($root, $choices, $seen): void {
            $contribution = $this->contributions->of($root);
            $claims = ContributionClaims::of($contribution);

            $now = $this->presenter->seen($this->presenter->parts($contribution, $claims));
            ksort($now);
            ksort($seen);

            // Chosen about what is not there any more, or reads differently.
            if ($now !== $seen) {
                throw ValidationException::withMessages(['seen' => __('Something changed since you opened this page. Look it over first.')]);
            }

            foreach ($choices as ['key' => $key, 'choice' => $choice]) {
                $this->choose($contribution, $claims, $key, $choice);
            }
        });

        AccountChanged::dispatch($root->account_id, AccountTopic::Approvals);
    }

    /**
     * What a name in it is, as it was seen.
     *
     * @param  array<string, string>  $seen
     */
    public function answer(Run $root, EntityMention $mention, array $seen, User $by, ?MentionAnswer $answer, ?Entity $entity, ?EntityType $type, ?string $name, bool $remember): void
    {
        DB::transaction(function () use ($root, $mention, $seen, $by, $answer, $entity, $type, $name, $remember): void {
            $contribution = $this->contributions->of($root);
            $claims = ContributionClaims::of($contribution);

            $now = $this->presenter->seen($this->presenter->parts($contribution, $claims));
            ksort($now);
            ksort($seen);

            if ($now !== $seen) {
                throw ValidationException::withMessages(['seen' => __('Something changed since you opened this page. Look it over first.')]);
            }

            $group = $claims->questions->byMention($mention) ?? $this->refuse();

            $this->questions->answer($group, $answer, $by, $entity, $type, $name, $remember);
        });
    }

    private function choose(Contribution $contribution, ContributionClaims $claims, string $key, ?string $choice): void
    {
        match (true) {
            preg_match('/^k(\d+)$/', $key, $match) === 1 => $this->chooseConflict($claims, (int) $match[1], $choice),
            preg_match('/^d(\d+)$/', $key, $match) === 1 => $this->chooseDocument($contribution, $claims, (int) $match[1], $choice),
            preg_match('/^h(\d+):([0-9a-f]{64})$/', $key, $match) === 1 => $this->chooseSection($contribution, $claims, (int) $match[1], $match[2], $choice),
            default => $this->chooseClaim($claims, $key, $choice),
        };
    }

    private function chooseClaim(ContributionClaims $claims, string $key, ?string $choice): void
    {
        $claim = $claims->claims->get($key);

        if ($claim === null || $claim->isConflict() || $claim->forced || $claim->hidden || ! in_array($choice, [Claim::ADD, Claim::OMIT, null], true)) {
            $this->refuse();
        }

        $this->store($claim, $choice);
    }

    /**
     * What contradicts one known fact is one choice.
     */
    private function chooseConflict(ContributionClaims $claims, int $knownId, ?string $choice): void
    {
        $group = $claims->conflicts()->get($knownId);

        if ($group === null || ! in_array($choice, [Claim::NEW, Claim::KEEP, null], true)) {
            $this->refuse();
        }

        foreach ($group as $claim) {
            $this->store($claim, $choice);
        }
    }

    private function chooseDocument(Contribution $contribution, ContributionClaims $claims, int $versionId, ?string $choice): void
    {
        $version = $this->version($contribution, $versionId);

        if ($claims->documents[$versionId]['forced'] || ! in_array($choice, [Claim::ADD, Claim::OMIT, null], true)) {
            $this->refuse();
        }

        DocumentVersion::query()->whereKey($version->id)->update(['review_choice' => $choice]);
    }

    private function chooseSection(Contribution $contribution, ContributionClaims $claims, int $versionId, string $hash, ?string $choice): void
    {
        $version = $this->version($contribution, $versionId);

        if (! isset($claims->sections[$versionId][$hash]) || ! in_array($choice, [Claim::ADD, Claim::OMIT, null], true)) {
            $this->refuse();
        }

        // As kept, without the suggestions worked out for the page.
        $kept = DocumentVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
        $leftOut = $kept->left_out ?? [];
        unset($leftOut[$hash]);

        if ($choice !== null) {
            $leftOut[$hash] = $choice === Claim::OMIT;
        }

        $kept->update(['left_out' => $leftOut === [] ? null : $leftOut]);
    }

    private function version(Contribution $contribution, int $versionId): DocumentVersion
    {
        return $contribution->waitingDocuments()->first(fn (Run $run): bool => $run->document_version_id === $versionId)->documentVersion
            ?? $this->refuse();
    }

    private function store(Claim $claim, ?string $choice): void
    {
        $claim->source instanceof KnowledgeFact
            ? KnowledgeFact::query()->whereKey($claim->source->id)->update(['review_choice' => $choice])
            : $claim->source->update(['choice' => $choice]);
    }

    private function refuse(): never
    {
        throw ValidationException::withMessages(['choices' => __('That choice does not fit what it is about.')]);
    }
}
