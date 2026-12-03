<?php

namespace App\Services\Knowledge\Enrichment;

use App\Enums\FactStatus;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\EntityLink;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeFactSource;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopicLink;
use App\Services\Knowledge\Facts\FactSources;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a version already had, when it is processed again.
 *
 * Its sections are built anew. One that reads the same as before keeps its
 * summary, its folders and its facts: that was paid for once, and a second
 * reading would say the same in other words, next to what is there. Only a
 * section that reads differently, or was never summarised, is asked about.
 *
 * Read afresh, on purpose, everything is asked about again and what was there
 * makes way (FactSources::vacate()); but a section with a fact a person
 * decided on keeps what it has, so that nothing decided comes back undecided.
 */
class SectionReuse
{
    public function __construct(
        private readonly FactSources $sources,
        private readonly SectionEnrichment $enrichment,
    ) {}

    /**
     * Hand what the sections of the earlier run had to the ones that replace
     * them, before the old ones go.
     *
     * @param  Collection<int, DocumentSection>  $before  the version's sections until now, in order
     * @param  list<DocumentSection>  $sections  the ones just built
     * @param  array<int, int>  $chunks  chunk id until now => the chunk with the same text now
     * @return array{kept_sections: int, read_anew_sections: int, expired_facts: int}
     */
    public function settle(DocumentVersion $version, Collection $before, array $sections, array $chunks, bool $afresh): array
    {
        // Facts are taken from it now and none ever were: marked as a core
        // document since. Its summaries were written without them.
        $afresh = $before->isNotEmpty() && ($afresh || $this->neverRead($version));
        $pairs = $this->pairs($before, $sections);
        $decided = $afresh ? $this->decided(array_keys($pairs)) : [];
        $kept = 0;
        $leaving = [];

        foreach ($before as $old) {
            $new = $pairs[$old->id] ?? null;

            if ($new === null || ($afresh && ! in_array($old->id, $decided, true))) {
                $leaving[] = $old->id;

                continue;
            }

            $this->move($old->id, $new->id);
            $kept++;
        }

        // The next version still knows which section it follows.
        foreach ($pairs as $oldId => $new) {
            DocumentSection::query()->where('previous_section_id', $oldId)->update(['previous_section_id' => $new->id]);
        }

        foreach ($chunks as $oldId => $newId) {
            KnowledgeFact::query()->where('chunk_id', $oldId)->update(['chunk_id' => $newId]);
            KnowledgeFactSource::query()->where('chunk_id', $oldId)->update(['chunk_id' => $newId]);
        }

        KnowledgeSummary::query()->where('summarizable_type', 'document_section')->whereIn('summarizable_id', $leaving)->delete();
        KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->whereIn('linkable_id', $leaving)->delete();

        return [
            'kept_sections' => $kept,
            'read_anew_sections' => $afresh ? count($leaving) : 0,
            'expired_facts' => $this->sources->vacate($version, $leaving)['expired'],
        ];
    }

    /**
     * Which section of before each new one replaces: the same text, in the
     * same order when a text stands in it more than once.
     *
     * @param  Collection<int, DocumentSection>  $before
     * @param  list<DocumentSection>  $sections
     * @return array<int, DocumentSection> old section id => new section
     */
    private function pairs(Collection $before, array $sections): array
    {
        $waiting = [];

        foreach ($sections as $section) {
            $waiting[$section->content_hash][] = $section;
        }

        $pairs = [];

        foreach ($before as $old) {
            if (($waiting[$old->content_hash] ?? []) !== []) {
                $pairs[$old->id] = array_shift($waiting[$old->content_hash]);
            }
        }

        return $pairs;
    }

    private function move(int $from, int $to): void
    {
        KnowledgeSummary::query()->where('summarizable_type', 'document_section')->where('summarizable_id', $from)->update(['summarizable_id' => $to]);
        KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->where('linkable_id', $from)->update(['linkable_id' => $to]);
        KnowledgeFact::query()->where('section_id', $from)->update(['section_id' => $to]);
        KnowledgeFactSource::query()->where('section_id', $from)->update(['section_id' => $to]);
    }

    /**
     * Sections with a fact a person set aside, tied to a client or project by
     * hand, or corrected.
     *
     * @param  list<int>  $sectionIds
     * @return list<int>
     */
    private function decided(array $sectionIds): array
    {
        return array_values(array_map(intval(...), KnowledgeFact::query()
            ->whereIn('section_id', $sectionIds)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('status', FactStatus::Ignored)->where('ignored_with_document', false))
                ->orWhereIn('id', EntityLink::query()->whereNotNull('knowledge_fact_id')->whereNotNull('created_by_user_id')->select('knowledge_fact_id'))
                ->orWhereIn('id', KnowledgeCorrection::query()->whereNotNull('knowledge_fact_id')->select('knowledge_fact_id')))
            ->distinct()
            ->pluck('section_id')
            ->all()));
    }

    private function neverRead(DocumentVersion $version): bool
    {
        return $this->enrichment->extractsFacts($version)
            && KnowledgeFact::query()->where('document_version_id', $version->id)->doesntExist()
            && KnowledgeFactSource::query()->where('document_version_id', $version->id)->doesntExist();
    }
}
