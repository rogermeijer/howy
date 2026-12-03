<?php

namespace App\Services\Runs;

use App\Enums\RunKind;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\Answer;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;

/**
 * For whom a run learned or answered, in short: how many claims are about
 * which client or project and how many about the whole organisation, which
 * of them are exceptions to a rule of the whole organisation, and the names
 * nobody has placed yet. For many runs at once.
 */
class RunClaims
{
    /**
     * @param  iterable<Run>  $runs
     * @return array<int, array{about: list<array{names: list<string>, count: int}>, organisation: int, exceptions: int, conflicts: int, known: int, for: list<string>, unplaced: list<array{name: string, guess: string|null}>}|null>
     */
    public function of(iterable $runs): array
    {
        $runs = collect($runs);
        $learning = $runs->filter(fn (Run $run): bool => $run->kind === RunKind::Learn);
        $answering = $runs->filter(fn (Run $run): bool => $run->kind === RunKind::Answer);

        $statements = Statement::query()
            ->whereIn('run_id', $learning->pluck('id'))
            ->where(fn ($query) => $query->whereNull('review')->orWhereNotIn('review', [StatementReviewStatus::Rejected, StatementReviewStatus::Replaced]))
            ->with(['entityLinks.entity', 'mentionTargets.mention.entity', 'mentionTargets.mention.suggestedEntity'])
            ->get(['id', 'run_id', 'verdict', 'review'])
            ->groupBy('run_id');

        // A document's facts are what its run learned.
        $byVersion = $learning->filter(fn (Run $run): bool => $run->document_version_id !== null && ! $statements->has($run->id));
        $facts = KnowledgeFact::query()
            ->whereIn('document_version_id', $byVersion->pluck('document_version_id'))
            ->with(['entityLinks.entity', 'mentionTargets.mention.entity', 'mentionTargets.mention.suggestedEntity'])
            ->get(['id', 'document_version_id', 'review_verdict'])
            ->groupBy('document_version_id');

        $answers = Answer::query()->whereIn('run_id', $answering->pluck('id'))->get(['id', 'run_id', 'entity_ids'])->keyBy('run_id');
        $names = Entity::query()->whereKey($answers->flatMap(fn (Answer $answer): array => $answer->entity_ids ?? [])->unique())->pluck('name', 'id');

        $result = [];

        foreach ($runs as $run) {
            $result[$run->id] = match ($run->kind) {
                RunKind::Learn => $this->summary($statements->has($run->id)
                    ? $statements->get($run->id, collect())->map(fn (Statement $statement): array => [$statement->verdict?->value, $statement->entityLinks, $statement->mentionTargets])->all()
                    : $facts->get((int) $run->document_version_id, collect())->map(fn (KnowledgeFact $fact): array => [$fact->review_verdict, $fact->entityLinks, $fact->mentionTargets])->all()),
                RunKind::Answer => [
                    ...$this->summary([]),
                    'for' => array_values(array_filter(array_map(fn (int $id): ?string => $names->get($id), $answers->get($run->id)->entity_ids ?? []))),
                ],
                default => null,
            };
        }

        return $result;
    }

    /**
     * @param  iterable<array{0: string|null, 1: iterable<EntityLink>, 2: iterable<EntityMentionTarget>}>  $claims  each claim's verdict, links and the names in it
     * @return array{about: list<array{names: list<string>, count: int}>, organisation: int, exceptions: int, conflicts: int, known: int, for: list<string>, unplaced: list<array{name: string, guess: string|null}>}
     */
    private function summary(iterable $claims): array
    {
        $groups = [];
        $counts = ['organisation' => 0, 'exceptions' => 0, 'conflicts' => 0, 'known' => 0];
        $unplaced = [];

        foreach ($claims as [$verdict, $links, $targets]) {
            match ($verdict) {
                StatementVerdict::Exception->value => $counts['exceptions']++,
                StatementVerdict::Conflict->value => $counts['conflicts']++,
                StatementVerdict::Duplicate->value => $counts['known']++,
                default => null,
            };

            // What is known already adds nothing for anyone.
            if ($verdict === StatementVerdict::Duplicate->value) {
                continue;
            }

            $names = [];

            foreach ($links as $link) {
                $names[] = $link->entity->name;
            }

            foreach ($targets as $target) {
                $mention = $target->mention;

                // Nobody said who it is, and Howy is not sure: it waits on the check page.
                if ($mention->resolution === null && ! $mention->certain && $mention->settled_at === null) {
                    $unplaced[$mention->normalized_mention] = ['name' => $mention->mention, 'guess' => $this->guess($mention)];
                    $names[] = $mention->mention.'?';
                } elseif ($mention->answer?->isEntity() === true) {
                    $names[] = $mention->entity->name ?? $mention->chosen_name ?? $mention->new_name ?? $mention->mention;
                }
            }

            $names = array_values(array_unique($names));
            sort($names);

            if ($names === []) {
                $counts['organisation']++;

                continue;
            }

            $key = implode('|', $names);
            $groups[$key] ??= ['names' => $names, 'count' => 0];
            $groups[$key]['count']++;
        }

        usort($groups, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'about' => $groups,
            ...$counts,
            'for' => [],
            'unplaced' => array_values($unplaced),
        ];
    }

    /**
     * What Howy thinks a name nobody placed is.
     */
    private function guess(EntityMention $mention): ?string
    {
        return $mention->suggestedEntity->name ?? $mention->new_name;
    }
}
