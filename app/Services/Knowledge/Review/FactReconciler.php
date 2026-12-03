<?php

namespace App\Services\Knowledge\Review;

use App\Enums\FactStatus;
use App\Enums\Locale;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Services\Knowledge\Ai\Agents\FactConflictChecker;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Holds new claims against the facts already known, before anything is
 * added: the same claim is a duplicate, a claim that cannot hold beside a
 * known fact is a conflict, the rest is new.
 *
 * Known means published and pending alike: a claim that waits for review in
 * another mail or document is not proposed a second time. Mail and documents
 * share the check; documents find their candidates by the embedding each new
 * fact already has, so the check costs no extra embedding.
 *
 * What a claim is about decides what it is held against: one about the whole
 * organisation against what is too, one about an entity against what is about
 * the same entity, and the rules of the whole organisation, which it can only
 * be an exception to.
 *
 * @phpstan-type Claim array{statement: string, valid_from: string|null, candidates: list<KnowledgeFact>, about?: array<int, string>}
 * @phpstan-type Judgement array{verdict: 'new'|'duplicate'|'conflict'|'exception', existing: KnowledgeFact|null, explanation: string|null, holds: 'new'|'known'|null}
 */
class FactReconciler
{
    public function __construct(
        private readonly AiGateway $ai,
        private readonly SectionEnrichment $enrichment,
    ) {}

    /**
     * Ask the conflict check about claims that have candidates, in groups.
     *
     * @param  array<string, Claim>  $open  keyed by an id the model refers back to
     * @return array<string, Judgement>
     */
    public function check(array $open, string $locale, Model $subject, string $step): array
    {
        $judged = [];
        $groups = [];
        $requests = [];

        foreach (array_chunk($open, max(1, (int) config('knowledge.review.conflict_group_size')), true) as $index => $group) {
            $entities = array_any($group, fn (array $claim): bool => ($claim['about'] ?? []) !== []);
            $groups['group:'.$index] = $group;
            $requests[] = new BatchRequest('group:'.$index, new FactConflictChecker($entities), $this->prompt($group, $locale, $subject), $step);
        }

        // No group needs another's verdicts: they are asked together.
        $responses = $this->ai->structuredMany($requests, $subject);

        foreach ($groups as $key => $group) {
            $response = $responses[$key];

            if ($response instanceof Throwable) {
                throw $response;
            }

            /** @var list<array{id?: string, verdict?: string, existing_fact_id?: int|null, explanation?: string, holds?: string}> $verdicts */
            $verdicts = is_array($response['verdicts'] ?? null) ? $response['verdicts'] : [];
            $byId = [];

            foreach ($verdicts as $verdict) {
                $byId[(string) ($verdict['id'] ?? '')] = $verdict;
            }

            foreach ($group as $id => $claim) {
                $verdict = $byId[$id] ?? [];
                $existing = collect($claim['candidates'])->firstWhere('id', (int) ($verdict['existing_fact_id'] ?? 0));
                $explanation = trim((string) ($verdict['explanation'] ?? ''));

                // A verdict that points at no fact we offered cannot be acted on.
                $judged[$id] = match ($existing === null ? 'new' : $this->within((string) ($verdict['verdict'] ?? 'new'), array_keys($claim['about'] ?? []), $existing)) {
                    'duplicate' => ['verdict' => 'duplicate', 'existing' => $existing, 'explanation' => null, 'holds' => null],
                    'exception' => ['verdict' => 'exception', 'existing' => $existing, 'explanation' => $explanation !== '' ? $explanation : null, 'holds' => null],
                    'contradicts' => [
                        'verdict' => 'conflict',
                        'existing' => $existing,
                        'explanation' => $explanation !== '' ? $explanation : null,
                        // Unsure, or not said: a person decides.
                        'holds' => in_array($verdict['holds'] ?? null, ['new', 'known'], true) ? $verdict['holds'] : null,
                    ],
                    default => ['verdict' => 'new', 'existing' => null, 'explanation' => null, 'holds' => null],
                };
            }
        }

        return $judged;
    }

    /**
     * What a verdict can be, given what the two are about: only what is about
     * the same can be a duplicate or a contradiction, whatever the model says.
     *
     * @param  list<int>  $about
     */
    private function within(string $verdict, array $about, KnowledgeFact $existing): string
    {
        $other = EntityScope::ids($existing);

        if (EntityScope::bears($about, $other)) {
            return $verdict === 'exception' ? 'contradicts' : $verdict;
        }

        return $about !== [] && $other === [] && in_array($verdict, ['contradicts', 'exception'], true) ? 'exception' : 'new';
    }

    /**
     * Judge the new facts of a version that waits for review, against every
     * other document and mail. Its own document's earlier version is not a
     * conflict: approving the version replaces it.
     *
     * @return array{checked: int, new: int, duplicate: int, conflict: int, exception: int}
     */
    public function reconcile(DocumentVersion $version): array
    {
        // What a changed section repeats word for word carries on as it is:
        // nothing to check.
        $repeats = array_map(fn (array $carried): int => $carried['proposed']->id, array_values($this->enrichment->carried($version)));

        $facts = KnowledgeFact::query()
            ->with(EntityScope::LOADS)
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->whereNull('review_verdict')
            ->whereKeyNot($repeats)
            ->orderBy('id')
            ->limit((int) config('knowledge.review.max_facts'))
            ->get();

        $counts = ['checked' => $facts->count(), 'new' => 0, 'duplicate' => 0, 'conflict' => 0, 'exception' => 0];
        $open = [];

        foreach ($facts as $fact) {
            $known = $this->otherSources(KnowledgeFact::query()->inScope(EntityScope::ids($fact)), $version->document_id)
                ->where('content_hash', $fact->content_hash)
                ->whereNotIn('status', FactStatus::gone())
                ->first();

            if ($known !== null) {
                $fact->update(['review_verdict' => 'duplicate', 'related_fact_id' => $known->id]);
                $counts['duplicate']++;

                continue;
            }

            $candidates = $this->nearest($fact, $version->document_id);

            if ($candidates === []) {
                $fact->update(['review_verdict' => 'new']);
                $counts['new']++;

                continue;
            }

            $open['N'.$fact->id] = ['statement' => $fact->statement, 'valid_from' => $fact->valid_from?->toDateString(), 'candidates' => $candidates, 'about' => EntityScope::names($fact)];
        }

        // Explained to the reviewer, in the language the knowledge base is in.
        $locale = KnowledgeLanguage::locale()->value;

        foreach ($this->check($open, $locale, $version, 'fact_conflicts') as $id => $judgement) {
            KnowledgeFact::query()->whereKey((int) substr($id, 1))->update([
                'review_verdict' => $judgement['verdict'],
                'related_fact_id' => $judgement['existing']?->id,
                'review_explanation' => $judgement['explanation'],
                'review_holds' => $judgement['holds'],
            ]);
            $counts[$judgement['verdict']]++;
        }

        return $counts;
    }

    /**
     * The known facts closest in meaning, by the embedding the fact has: those
     * about the same first, then the rules of the whole organisation.
     *
     * @return list<KnowledgeFact>
     */
    private function nearest(KnowledgeFact $fact, int $documentId): array
    {
        if ($fact->embedding === null) {
            return [];
        }

        $literal = '['.implode(',', $fact->embedding).']';
        $limit = (int) config('knowledge.review.conflict_candidates');
        $about = EntityScope::ids($fact);

        return DB::transaction(function () use ($literal, $limit, $about, $documentId): array {
            // Keep scanning the index until enough rows pass the filters: what
            // is about one client is a handful among everything else.
            DB::statement("SET LOCAL hnsw.iterative_scan = 'relaxed_order'");
            DB::statement('SET LOCAL hnsw.ef_search = 100');

            $nearest = [];

            foreach ($about === [] ? [[]] : [$about, []] as $scope) {
                $nearest = [...$nearest, ...$this->otherSources(KnowledgeFact::query()->with(EntityScope::LOADS)->inScope($scope), $documentId)
                    ->whereIn('status', [...FactStatus::live(), FactStatus::Proposed])
                    ->whereNotNull('embedding')
                    ->whereRaw('knowledge_facts.embedding <=> ?::vector <= ?', [$literal, 1 - (float) config('knowledge.review.min_similarity')])
                    ->orderByRaw('knowledge_facts.embedding <=> ?::vector', [$literal])
                    ->limit($limit - count($nearest))
                    ->get()
                    ->all()];
            }

            return $nearest;
        });
    }

    /**
     * The facts that count closest in meaning to one that goes somewhere new:
     * what holds there, about the same first, then the rules of the whole
     * organisation. What goes along with it is not held against it.
     *
     * @param  list<int>  $scope  what it will be about; none for the whole organisation
     * @param  list<int>  $except  facts that go along
     * @return list<KnowledgeFact>
     */
    public function nearestIn(KnowledgeFact $fact, array $scope, array $except): array
    {
        if ($fact->embedding === null) {
            return [];
        }

        $literal = '['.implode(',', $fact->embedding).']';
        $limit = (int) config('knowledge.review.conflict_candidates');

        return DB::transaction(function () use ($literal, $limit, $scope, $except, $fact): array {
            DB::statement("SET LOCAL hnsw.iterative_scan = 'relaxed_order'");
            DB::statement('SET LOCAL hnsw.ef_search = 100');

            $nearest = [];

            foreach ($scope === [] ? [[]] : [$scope, []] as $within) {
                $nearest = [...$nearest, ...KnowledgeFact::query()
                    ->with(EntityScope::LOADS)
                    ->inScope($within)
                    ->whereIn('status', FactStatus::live())
                    ->whereKeyNot([$fact->id, ...$except])
                    ->whereNotNull('embedding')
                    ->whereRaw('knowledge_facts.embedding <=> ?::vector <= ?', [$literal, 1 - (float) config('knowledge.review.min_similarity')])
                    ->orderByRaw('knowledge_facts.embedding <=> ?::vector', [$literal])
                    ->limit(max(0, $limit - count($nearest)))
                    ->get()
                    ->all()];
            }

            return $nearest;
        });
    }

    /**
     * @param  Builder<KnowledgeFact>  $query
     * @return Builder<KnowledgeFact>
     */
    private function otherSources($query, int $documentId)
    {
        return $query->where(fn ($query) => $query->whereNull('document_id')->orWhere('document_id', '!=', $documentId));
    }

    /**
     * @param  array<string, Claim>  $open
     */
    private function prompt(array $open, string $locale, Model $subject): string
    {
        $blocks = [];
        $from = $this->origin($subject);

        foreach ($open as $id => $claim) {
            $about = $claim['about'] ?? [];
            $facts = array_map(
                fn (KnowledgeFact $fact): string => "  <fact id=\"{$fact->id}\"".($fact->valid_from ? " valid_from=\"{$fact->valid_from->toDateString()}\"" : '').$this->origin($fact->source).($about === [] ? '' : $this->about(EntityScope::names($fact))).">{$fact->statement}</fact>",
                $claim['candidates'],
            );

            $blocks[] = "<statement id=\"{$id}\"".($claim['valid_from'] ? " valid_from=\"{$claim['valid_from']}\"" : '').$from.($about === [] ? '' : $this->about($about)).">\n  {$claim['statement']}\n".implode("\n", $facts)."\n</statement>";
        }

        return 'Explain in: '.(Locale::tryFrom($locale)?->label() ?? $locale)."\n\n".implode("\n\n", $blocks);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function about(array $names): string
    {
        return $names === [] ? ' scope="company"' : ' about="'.e(implode(', ', $names)).'"';
    }

    /**
     * What kind of source a claim comes from and from when, to weigh one
     * against another: never whose mail it is, or what a document is called.
     */
    private function origin(?Model $source): string
    {
        [$kind, $date] = match (true) {
            $source instanceof Email => ['mail', $source->received_at],
            $source instanceof DocumentVersion => [$source->document->is_core ? 'core document' : 'document', $source->document->effective_date ?? $source->created_at],
            default => [null, null],
        };

        return $kind === null ? '' : " source=\"{$kind}\"".($date === null ? '' : " dated=\"{$date->toDateString()}\"");
    }
}
