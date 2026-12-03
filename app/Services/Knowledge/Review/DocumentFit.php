<?php

namespace App\Services\Knowledge\Review;

use App\Enums\AccountTopic;
use App\Enums\KnowledgeFit;
use App\Events\AccountChanged;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeFact;
use App\Services\Knowledge\Ai\Agents\DocumentFitJudge;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\Entities\DocumentEntities;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whether a version that waits for approval belongs in this knowledge base.
 *
 * The check of its facts cannot tell: what another organisation says about
 * itself contradicts little of what is known here, it is simply about
 * something else. So the document as a whole is held against what the
 * knowledge base is about. It decides nothing: the reviewer does.
 */
class DocumentFit
{
    /** Contradictions and headings worth naming; more add nothing. */
    private const int MAX_CONFLICTS = 20;

    private const int MAX_HEADINGS = 10;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly KnowledgeProfileWriter $profiles,
        private readonly ApprovalQueue $queue,
        private readonly DocumentEntities $entities,
    ) {}

    /**
     * Judged only once there is something to hold it against.
     */
    public function canJudge(): bool
    {
        return $this->ai->enabled() && $this->profiles->text() !== null;
    }

    public function judge(DocumentVersion $version): void
    {
        [$request, $sections] = $this->request($version);

        $this->apply($version, $sections, $this->ai->structured($request->agent, $request->prompt, $request->step, $version));
    }

    /**
     * @return array{BatchRequest, Collection<int, DocumentSection>}
     */
    private function request(DocumentVersion $version): array
    {
        $sections = DocumentSection::query()->with('summary')->where('document_version_id', $version->id)->orderBy('ordinal')->get();
        $ties = $this->entities->ties($version);

        return [new BatchRequest('version:'.$version->id, new DocumentFitJudge($ties !== []), $this->prompt($version, $sections->all(), $ties), 'document_fit', $version), $sections];
    }

    /**
     * @param  Collection<int, DocumentSection>  $sections
     * @param  array<string, mixed>  $result
     */
    private function apply(DocumentVersion $version, Collection $sections, array $result): void
    {
        $verdict = KnowledgeFit::tryFrom((string) ($result['verdict'] ?? ''));
        $reason = trim((string) ($result['reason'] ?? ''));
        $unfitting = $sections->whereIn('id', array_map(intval(...), (array) ($result['unfitting_section_ids'] ?? [])));

        // Headings and hashes, not ids: they still say something once the
        // version is processed again, or turned down and its sections gone.
        $version->update(['fit' => $verdict === null ? null : [
            'verdict' => $verdict->value,
            'reason' => $reason !== '' ? $reason : null,
            'sections' => $sections->count(),
            'unfitting' => $unfitting->count(),
            'headings' => array_values($unfitting->pluck('heading')->filter()->unique()->take(self::MAX_HEADINGS)->all()),
            'hashes' => array_values($unfitting->pluck('content_hash')->unique()->all()),
        ]]);
    }

    /**
     * What the knowledge base is about changed: so may what belongs in it.
     */
    public function judgeWaiting(): int
    {
        $waiting = DocumentVersion::query()->whereKey($this->queue->documents()->pluck('document_version_id'));

        // Nothing left to hold them against.
        if ($this->profiles->text() === null) {
            $waiting->update(['fit' => null]);

            return 0;
        }

        $versions = $this->canJudge() ? $waiting->get() : collect();

        $requests = [];
        $sections = [];

        foreach ($versions as $version) {
            [$requests[], $sections[$version->id]] = $this->request($version);
        }

        // Every waiting version is held against the same, apart from the others.
        $results = $this->ai->structuredMany($requests);

        foreach ($versions as $version) {
            $result = $results['version:'.$version->id];

            // It keeps the judgement it had; the others still get theirs.
            if ($result instanceof Throwable) {
                report($result);

                continue;
            }

            $this->apply($version, $sections[$version->id], $result);
        }

        if ($versions->isNotEmpty()) {
            AccountChanged::dispatch($versions[0]->account_id, AccountTopic::Approvals);
        }

        return $versions->count();
    }

    /**
     * @param  array<int, DocumentSection>  $sections
     * @param  list<array{name: string, is: string, reason: string|null}>  $ties  what it is about that this organisation has to do with
     */
    private function prompt(DocumentVersion $version, array $sections, array $ties): string
    {
        $profile = $this->profiles->current();
        $document = $version->document;
        $previous = $version->previous();

        $outline = implode("\n", array_map(
            fn (DocumentSection $section): string => "- [{$section->id}] ".($section->heading_path ?: '(introduction)').': '.($section->summary->text ?? ''),
            $sections,
        ));

        $facts = KnowledgeFact::query()->where('document_version_id', $version->id);
        $counts = array_map(fn (array $verdicts): int => (clone $facts)->whereIn('review_verdict', $verdicts)->count(), [['new', 'exception'], ['duplicate'], ['conflict']]);
        $conflicts = (clone $facts)
            ->with('relatedFact')
            ->where('review_verdict', 'conflict')
            ->orderBy('id')
            ->limit(self::MAX_CONFLICTS)
            ->get()
            ->map(fn (KnowledgeFact $fact): string => "- \"{$fact->statement}\" against the known \"{$fact->relatedFact?->statement}\"")
            ->implode("\n");

        return implode("\n\n", array_filter([
            KnowledgeLanguage::instruction(),
            "<knowledge_base>\n<about written_by=\"".($profile?->isManual() ? 'an administrator' : 'the knowledge base itself')."\">\n{$profile?->text}\n</about>\n"
                .$this->profiles->material((int) config('knowledge.fit.material_max_chars'), $document)."\n</knowledge_base>",
            '<document title="'.e($document->title).'" file="'.e($version->original_filename)."\">\n"
                .'Summary: '.($version->summary->text ?? '–')."\n\nSections:\n"
                .Str::limit($outline, (int) config('knowledge.fit.outline_max_chars'), '…')
                ."\n\nFacts: {$counts[0]} new, {$counts[1]} already known, {$counts[2]} contradict a known fact"
                .($conflicts === '' ? '' : "\n{$conflicts}")."\n</document>",
            $ties === [] ? null : "<about>\n".implode("\n", array_map(
                fn (array $tie): string => '  <tie name="'.e($tie['name']).'" is="'.e($tie['is']).'">'.e((string) $tie['reason']).'</tie>',
                $ties,
            ))."\n</about>",
            $previous === null ? null : '<replaces title="'.e($document->title)."\">\n".($previous->summary->text ?? '–')."\n</replaces>",
        ]));
    }
}
