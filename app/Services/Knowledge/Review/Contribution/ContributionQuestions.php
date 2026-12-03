<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\MentionAnswer;
use App\Models\DocumentVersion;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a contribution is about: the names in it that something which still
 * waits depends on, each asked once, whether the mail says it or a document.
 * What was turned down or replaced asks nothing any more.
 */
class ContributionQuestions
{
    /**
     * @param  Collection<string, Collection<int, EntityMention>>  $questions  by the name as it is compared
     */
    private function __construct(public readonly Collection $questions) {}

    public static function of(Contribution $contribution): self
    {
        $statements = $contribution->waitingTexts()
            ->flatMap(fn (Run $run): Collection => $run->statements->toBase())
            ->filter(fn (Statement $statement): bool => $statement->isPending())
            ->pluck('id');
        $versions = $contribution->waitingDocuments()->pluck('document_version_id')->filter();

        $mentions = EntityMention::query()
            ->with(['entity.type', 'suggestedEntity.type', 'type', 'chosenType', 'resolvedBy', 'targets'])
            ->whereNull('settled_at')
            ->where(fn (Builder $query) => $query
                ->whereHas('targets', fn (Builder $targets) => $targets
                    ->whereIn('statement_id', $statements)
                    ->orWhereIn('document_version_id', $versions)
                    ->orWhereIn('knowledge_fact_id', KnowledgeFact::query()->whereIn('document_version_id', $versions)->select('id')))
                // Asked while going through what is known already.
                ->when($contribution->waitsForNames(), fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('run_id', $contribution->root->id)->whereHas('targets'))))
            ->orderBy('id')
            ->get();

        return new self($mentions->toBase()->groupBy('normalized_mention'));
    }

    /**
     * @return Collection<int, EntityMention>
     */
    public function mentions(): Collection
    {
        return $this->questions->flatten(1);
    }

    /**
     * What is asked by the name this mention stands for.
     *
     * @return Collection<int, EntityMention>|null
     */
    public function byMention(EntityMention $mention): ?Collection
    {
        return $this->questions->first(fn (Collection $group): bool => $group->contains('id', $mention->id));
    }

    /**
     * Those about a document as a whole.
     *
     * @return Collection<int, EntityMention>
     */
    public function ofDocument(DocumentVersion $version): Collection
    {
        return $this->mentions()->filter(fn (EntityMention $mention): bool => $mention->targets->contains(fn (EntityMentionTarget $target): bool => $target->document_version_id === $version->id))->values();
    }

    /**
     * The document is about something we have to do with, whoever it is by.
     */
    public function tied(DocumentVersion $version): bool
    {
        return $this->ofDocument($version)->contains(fn (EntityMention $mention): bool => in_array($mention->answer, [MentionAnswer::Existing, MentionAnswer::New, MentionAnswer::Own, MentionAnswer::None], true));
    }

    /**
     * The document is about another organisation that has nothing to do with us.
     */
    public function outside(DocumentVersion $version): ?EntityMention
    {
        $mentions = $this->ofDocument($version);

        return $mentions->isNotEmpty() && $mentions->every(fn (EntityMention $mention): bool => $mention->answer === MentionAnswer::Outside) ? $mentions->first() : null;
    }

    /**
     * A claim that is about nothing but organisations that do not belong here.
     */
    public function claimOutside(Statement|KnowledgeFact $claim): ?EntityMention
    {
        $mentions = $claim->mentionTargets->map(fn (EntityMentionTarget $target): EntityMention => $target->mention);

        return $mentions->isNotEmpty() && $mentions->every(fn (EntityMention $mention): bool => $mention->answer === MentionAnswer::Outside) ? $mentions->first() : null;
    }

    /**
     * Names someone has to place before what is about them can go in.
     *
     * @param  Collection<string, Claim>  $claims
     * @return Collection<string, Collection<int, EntityMention>>
     */
    public function open(Collection $claims): Collection
    {
        $going = $claims
            ->filter(fn (Claim $claim): bool => $claim->goesIn() !== false)
            ->flatMap(fn (Claim $claim): Collection => $claim->source->mentionTargets->pluck('entity_mention_id')->toBase())
            ->unique();

        return $this->questions->filter(fn (Collection $group): bool => $group->contains(fn (EntityMention $mention): bool => $mention->answer === null)
            && $group->contains(fn (EntityMention $mention): bool => $going->contains($mention->id)));
    }

    /**
     * What is about them is still being judged again.
     */
    public function judging(): bool
    {
        return $this->mentions()->contains(fn (EntityMention $mention): bool => $mention->judging_at !== null);
    }
}
