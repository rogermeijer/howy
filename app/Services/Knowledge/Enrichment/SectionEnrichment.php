<?php

namespace App\Services\Knowledge\Enrichment;

use App\Enums\FactStatus;
use App\Enums\SectionChange;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeFactSource;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopicLink;
use App\Services\Knowledge\Ai\Agents\SectionEnricher;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\Facts\FactPassage;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\TokenEstimator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Summaries and facts per section.
 *
 * What did not change since the previous version is carried over without a
 * single token: its summary is copied, its facts move to the new version and
 * keep their identity, its folder links come along. Facts of sections that
 * changed or disappeared expire, and are linked to their successor when a new
 * fact about the same subject replaces them. For a version that waits for
 * review the facts only change hands when it is approved.
 */
class SectionEnrichment
{
    public function __construct(
        private readonly TokenEstimator $tokens,
        private readonly FactSources $sources,
    ) {}

    /**
     * Copy what an unchanged section already has: its summary and its folder
     * links. The facts follow only for a published version; a version that
     * waits for review leaves the live facts alone until it is approved.
     *
     * @return array{summaries: int, facts: int, links: int, expired: int}
     */
    public function carryOver(DocumentVersion $version): array
    {
        $previous = $version->previous();
        $counts = ['summaries' => 0, 'facts' => 0, 'links' => 0, 'expired' => 0];

        if ($previous === null) {
            return $counts;
        }

        return DB::transaction(function () use ($version, $counts): array {
            foreach ($this->unchangedSections($version) as $section) {
                $old = (int) $section->previous_section_id;

                // Processed again, it has them from its own earlier run (SectionReuse).
                if (KnowledgeSummary::query()->where('summarizable_type', 'document_section')->where('summarizable_id', $section->id)->exists()) {
                    continue;
                }

                $summary = KnowledgeSummary::query()->where('summarizable_type', 'document_section')->where('summarizable_id', $old)->first();

                if ($summary !== null) {
                    $summary->replicate(['account_id'])->fill(['summarizable_id' => $section->id])->save();
                    $counts['summaries']++;
                }

                foreach (KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->where('linkable_id', $old)->get() as $link) {
                    KnowledgeTopicLink::query()->firstOrCreate(
                        ['topic_id' => $link->topic_id, 'linkable_type' => 'document_section', 'linkable_id' => $section->id],
                        $link->only(['relevance', 'origin']),
                    );
                    $counts['links']++;
                }
            }

            return $version->isApproved() ? [...$counts, ...$this->handOver($version)] : $counts;
        });
    }

    /**
     * The previous version's facts give way to this version: those of
     * unchanged sections move along and keep their identity, the rest expire
     * (unless stated somewhere else too) and are linked to the new fact about
     * the same subject that replaces them. Runs when a version is published.
     *
     * @return array{facts: int, expired: int}
     */
    public function handOver(DocumentVersion $version): array
    {
        $previous = $version->previous();

        if ($previous === null) {
            return ['facts' => 0, 'expired' => 0];
        }

        return DB::transaction(function () use ($version, $previous): array {
            $handedOver = $this->sources->handOver($previous, $version, $this->unchangedByPrevious($version), $this->carried($version));

            // Facts written while this version waited for review replace the
            // ones that only expired now.
            $facts = KnowledgeFact::query()
                ->with('section')
                ->where('document_version_id', $version->id)
                ->whereNotNull('subject')
                ->get();

            foreach ($facts as $fact) {
                $this->supersede($fact, $fact->section?->previous_section_id);
            }

            return $handedOver;
        });
    }

    /**
     * What approving this version would do to the facts of the version it
     * follows, shown before anyone decides. Null for a first version.
     *
     * @return array{previous: DocumentVersion, expire: list<KnowledgeFact>, keep: list<array{fact: KnowledgeFact, here: Collection<int, KnowledgeFactSource>, source: KnowledgeFactSource, elsewhere: bool}>, carry: list<array{fact: KnowledgeFact, here: Collection<int, KnowledgeFactSource>, proposed: KnowledgeFact, from: int, to: DocumentSection}>}|null
     */
    public function handOverPlan(DocumentVersion $version): ?array
    {
        $previous = $version->previous();

        return $previous === null ? null : ['previous' => $previous, ...$this->sources->handOverPlan($previous, $this->unchangedByPrevious($version), $this->carried($version))];
    }

    /**
     * What a changed section of this version states word for word as the
     * section it was: the fact that carries on (by id), the proposed repeat
     * that goes in its favour, and the section it moves from and to. Nothing
     * about it changed, so it is not checked or decided on again.
     *
     * @return array<int, array{proposed: KnowledgeFact, from: int, to: DocumentSection}>
     */
    public function carried(DocumentVersion $version): array
    {
        $changed = DocumentSection::query()
            ->where('document_version_id', $version->id)
            ->where('change_type', SectionChange::Changed)
            ->whereNotNull('previous_section_id')
            ->whereNotIn('content_hash', $version->leftOutHashes())
            ->get()
            ->keyBy('id');

        if ($changed->isEmpty()) {
            return [];
        }

        $proposed = KnowledgeFact::query()
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->whereIn('section_id', $changed->keys())
            ->orderBy('id')
            ->get();

        $before = KnowledgeFactSource::query()
            ->with('fact')
            ->whereIn('section_id', $changed->pluck('previous_section_id'))
            ->whereHas('fact', fn ($query) => $query->whereNot('status', FactStatus::Expired))
            ->get();

        $carried = [];

        foreach ($proposed as $fact) {
            $section = $changed->get((int) $fact->section_id);

            if ($section === null) {
                continue;
            }

            $source = $before->first(fn (KnowledgeFactSource $source): bool => $source->section_id === $section->previous_section_id
                && $source->fact->content_hash === $fact->content_hash
                && ! isset($carried[$source->knowledge_fact_id]));

            if ($source !== null) {
                $carried[$source->knowledge_fact_id] = ['proposed' => $fact, 'from' => (int) $section->previous_section_id, 'to' => $section];
            }
        }

        return $carried;
    }

    /**
     * Sections with text of their own and no summary yet.
     *
     * @return Collection<int, DocumentSection>
     */
    public function pending(DocumentVersion $version): Collection
    {
        return DocumentSection::query()
            ->where('document_version_id', $version->id)
            ->whereHas('chunks')
            ->whereDoesntHave('summary')
            ->with('chunks')
            ->orderBy('ordinal')
            ->get();
    }

    /**
     * Sections that need no request: short ones of a document facts are not
     * taken from. Their text is their summary, written here; what is left is
     * asked about.
     *
     * @param  Collection<int, DocumentSection>  $pending
     * @return Collection<int, DocumentSection>
     */
    public function settle(DocumentVersion $version, Collection $pending): Collection
    {
        if ($this->extractsFacts($version)) {
            return $pending;
        }

        return $pending->reject(function (DocumentSection $section) use ($version): bool {
            if (! $this->standsAsSummary($section, $version)) {
                return false;
            }

            $this->summarise($section, $this->text($section), 'text');

            return true;
        })->values();
    }

    public function request(DocumentSection $section, DocumentVersion $version): BatchRequest
    {
        $document = $version->document;
        $text = $this->text($section);

        $prompt = implode("\n", array_filter([
            KnowledgeLanguage::instruction(),
            "Document: {$document->title}",
            'Section: '.($section->heading_path ?: '(introduction)'),
            $section->page_from ? "Pages: {$section->page_from}–{$section->page_to}" : null,
            $this->extractsFacts($version)
                ? 'Extract the facts of this section.'
                : 'This is not a core document: do not extract facts, return an empty list.',
            $this->standsAsSummary($section, $version)
                ? 'The section is short enough to be its own summary: return an empty summary.'
                : null,
            '',
            "<section>\n{$text}\n</section>",
        ], fn (?string $line): bool => $line !== null));

        return new BatchRequest('section:'.$section->id, new SectionEnricher, $prompt, 'summary');
    }

    /**
     * A section so short that a summary of two to four sentences would only
     * repeat it, in the language summaries are written in: its own text says
     * it best, and costs nothing.
     */
    public function standsAsSummary(DocumentSection $section, DocumentVersion $version): bool
    {
        $max = (int) config('knowledge.enrichment.verbatim_max_tokens');

        return $max > 0
            && $section->token_count <= $max
            && $version->document->language === KnowledgeLanguage::locale();
    }

    private function text(DocumentSection $section): string
    {
        return $section->chunks->pluck('content')->implode("\n\n");
    }

    private function summarise(DocumentSection $section, string $summary, string $model): void
    {
        KnowledgeSummary::query()->updateOrCreate(
            ['summarizable_type' => 'document_section', 'summarizable_id' => $section->id],
            ['text' => $summary, 'token_count' => $this->tokens->count($summary), 'input_hash' => $section->content_hash, 'model' => $model],
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function apply(DocumentSection $section, DocumentVersion $version, array $result, string $model): int
    {
        $summary = trim((string) ($result['summary'] ?? ''));

        if ($this->standsAsSummary($section, $version)) {
            $this->summarise($section, $this->text($section), 'text');
        } elseif ($summary !== '') {
            $this->summarise($section, $summary, $model);
        }

        // A section left out of a published version stays out.
        if (! $this->extractsFacts($version) || ($version->isApproved() && in_array($section->content_hash, $version->leftOutHashes(), true))) {
            return 0;
        }

        /** @var list<array{statement?: string, quote?: string, subject?: string, valid_from?: string|null, confidence?: float|int}> $facts */
        $facts = is_array($result['facts'] ?? null) ? $result['facts'] : [];
        $created = 0;

        foreach ($facts as $fact) {
            $statement = trim((string) ($fact['statement'] ?? ''));

            if ($statement === '') {
                continue;
            }

            $subject = mb_strtolower(trim((string) ($fact['subject'] ?? ''))) ?: null;
            $hash = hash('sha256', mb_strtolower((string) preg_replace('/\s+/u', ' ', $statement)));

            // Kept only when it really stands in the section: the words a
            // reviewer is shown, and the chunk that holds them.
            $quote = trim((string) ($fact['quote'] ?? ''));
            $quoted = $quote === '' ? null : $section->chunks->first(fn (KnowledgeChunk $chunk): bool => FactPassage::locate($chunk->content, $quote) !== null);

            // The same claim twice in one version is one fact.
            if (KnowledgeFact::query()->where('document_version_id', $version->id)->where('content_hash', $hash)->exists()) {
                continue;
            }

            $new = KnowledgeFact::create([
                'source_type' => 'document_version',
                'source_id' => $version->id,
                'document_id' => $version->document_id,
                'document_version_id' => $version->id,
                'section_id' => $section->id,
                'chunk_id' => ($quoted ?? $this->bestChunk($section->chunks, $statement))?->id,
                'statement' => $statement,
                'quote' => $quoted === null ? null : $quote,
                'subject' => $subject === null ? null : mb_substr($subject, 0, 120),
                'status' => match (true) {
                    ! $version->isApproved() => FactStatus::Proposed,
                    $version->document->is_core => FactStatus::Core,
                    default => FactStatus::Supplementary,
                },
                'valid_from' => $this->date($fact['valid_from'] ?? null) ?? $version->document->effective_date?->toDateString(),
                'confidence' => isset($fact['confidence']) ? max(0, min(1, (float) $fact['confidence'])) : null,
                'page_from' => $section->page_from,
                'page_to' => $section->page_to,
                'content_hash' => $hash,
                'search_config' => KnowledgeLanguage::searchConfiguration(),
            ]);
            $created++;

            $this->supersede($new, $section->previous_section_id);
        }

        return $created;
    }

    /**
     * Facts are taken from core documents, and from what was shared by mail:
     * like a mail's statements, those are proposed and then supplementary.
     */
    public function extractsFacts(DocumentVersion $version): bool
    {
        return $version->document->is_core || $version->isFromMail();
    }

    /**
     * This version's unchanged sections, by the section they were before. One
     * that is left out takes its facts along no more.
     *
     * @return array<int, DocumentSection>
     */
    private function unchangedByPrevious(DocumentVersion $version): array
    {
        $unchanged = [];

        foreach ($this->unchangedSections($version)->whereNotIn('content_hash', $version->leftOutHashes()) as $section) {
            $unchanged[(int) $section->previous_section_id] = $section;
        }

        return $unchanged;
    }

    /**
     * Sections of this version that are the same as in the one before.
     *
     * @return Collection<int, DocumentSection>
     */
    private function unchangedSections(DocumentVersion $version): Collection
    {
        return DocumentSection::query()
            ->where('document_version_id', $version->id)
            ->where('change_type', SectionChange::Unchanged)
            ->whereNotNull('previous_section_id')
            ->get();
    }

    /**
     * An expired fact about the same subject in the section this one
     * replaces is superseded by it.
     */
    private function supersede(KnowledgeFact $fact, ?int $previousSectionId): void
    {
        if ($fact->subject === null || $previousSectionId === null) {
            return;
        }

        KnowledgeFact::query()
            ->where('section_id', $previousSectionId)
            ->where('status', FactStatus::Expired)
            ->where('subject', $fact->subject)
            ->whereNull('superseded_by_id')
            ->update(['superseded_by_id' => $fact->id]);
    }

    /**
     * The chunk that shares the most words with the fact: where to point a
     * reader who wants to see it in context.
     *
     * @param  Collection<int, KnowledgeChunk>  $chunks
     */
    private function bestChunk(Collection $chunks, string $statement): ?KnowledgeChunk
    {
        $words = fn (string $text): array => array_flip(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: []);
        $wanted = $words($statement);

        return $chunks->sortByDesc(fn (KnowledgeChunk $chunk): int => count(array_intersect_key($wanted, $words($chunk->content))))->first();
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
    }
}
