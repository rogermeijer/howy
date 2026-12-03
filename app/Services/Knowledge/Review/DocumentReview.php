<?php

namespace App\Services\Knowledge\Review;

use App\Enums\ConfirmationResolution;
use App\Enums\FactStatus;
use App\Enums\KnowledgeOrigin;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\TopicReview;
use App\Jobs\Knowledge\RefreshTopicSummaries;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeSummary;
use App\Models\KnowledgeTopic;
use App\Models\KnowledgeTopicLink;
use App\Models\User;
use App\Services\Knowledge\Enrichment\SectionEnrichment;
use App\Services\Knowledge\Enrichment\TopicOrganizer;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Runs\DocumentRuns;
use App\Services\Runs\RunLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * An administrator decides on a processed version before anything of it is
 * searched. Approving publishes it in one go: its chunks answer, its facts
 * count, the version it follows hands over. Rejecting removes everything it
 * brought, but remembers the file, so the same file sent again is recognised
 * and stays out.
 */
class DocumentReview
{
    public function __construct(
        private readonly SectionEnrichment $enrichment,
        private readonly TopicOrganizer $topics,
        private readonly FactSources $sources,
        private readonly RunLedger $ledger,
        private readonly DocumentRuns $runs,
        private readonly ClaimRelease $claims,
        private readonly EntityLinks $entities,
        private readonly IgnoredKnowledge $ignored,
    ) {}

    /**
     * @param  list<int>  $omit  new facts the reviewer leaves out: never added, also
     *                           those that contradict a known fact that is kept
     */
    public function approve(DocumentVersion $version, User $reviewer, array $omit = []): void
    {
        DB::transaction(function () use ($version, $reviewer, $omit): void {
            $this->lock($version);

            if (! $version->awaitsApproval()) {
                throw new InvalidArgumentException('This version is not waiting for approval.');
            }

            $document = $version->document;

            // What the reviewer left out does not go in.
            $this->leaveOut($version, $omit);

            $version->update(['approved_at' => now(), 'approved_by_user_id' => $reviewer->id]);

            $previous = $version->previous();

            if ($previous !== null) {
                $this->entities->carryOver($previous, $version);
            }

            // Taken back in, if it was set aside: what it took along comes back with it.
            $wasIgnored = $document->isIgnored();
            $document->update(['current_version_id' => $version->id, 'ignored_at' => null, 'ignored_by_user_id' => null]);
            $version->makeCurrent();

            $this->enrichment->handOver($version);

            if ($wasIgnored) {
                $this->ignored->restoreFacts($this->ignored->takenAlong($document));
            }
            $this->settleConflicts($version);
            $this->confirmKnown($version);

            KnowledgeFact::query()
                ->where('document_version_id', $version->id)
                ->where('status', FactStatus::Proposed)
                ->update(['status' => $document->is_core ? FactStatus::Core : FactStatus::Supplementary]);

            $this->markTopicsStale($version);

            // An older draft lost the race; a newer one was compared with what
            // was live before and is compared again with what is live now.
            $drafts = $document->versions()
                ->whereNull('approved_at')
                ->whereKeyNot($version->id)
                ->whereNull('rejected_at')
                ->get();

            foreach ($drafts as $other) {
                $other->version_number < $version->version_number
                    ? $this->strip($other, ConfirmationResolution::Withdrawn, null, (string) __('Replaced by version :version before it was approved.', ['version' => $version->version_number]))
                    : $this->runs->start($other, RunTrigger::System);
            }

            $document->touch();

            $run = $version->currentRun()->firstOrFail();
            $this->ledger->resolve($run, RunStepType::ConfirmPublish, ConfirmationResolution::Approved, $reviewer, RunOutcome::Published);
        });

        RefreshTopicSummaries::dispatchOnCommit();
    }

    /**
     * The version as it is now, for as long as this takes: not as whoever
     * asks loaded it, a moment or an approval ago.
     */
    private function lock(DocumentVersion $version): void
    {
        DocumentVersion::query()->whereKey($version->id)->lockForUpdate()->first();
        $version->refresh();
    }

    /**
     * @param  list<int>  $factIds
     */
    private function leaveOut(DocumentVersion $version, array $factIds): void
    {
        $facts = KnowledgeFact::query()->where('document_version_id', $version->id)->where('status', FactStatus::Proposed)->whereKey($factIds)->pluck('id');

        $this->claims->release(array_values(array_map(intval(...), $facts->all())));
        KnowledgeTopicLink::query()->where('linkable_type', 'knowledge_fact')->whereIn('linkable_id', $facts)->delete();
        KnowledgeFact::query()->whereKey($facts)->delete();
    }

    /**
     * A claim the knowledge base already holds is not added again: this
     * version becomes one more source of the known fact. One that is itself
     * still waiting is not relied on and goes in as a fact of its own, and so
     * does what turned out to be about something else.
     */
    private function confirmKnown(DocumentVersion $version): void
    {
        $duplicates = KnowledgeFact::query()
            ->with([...EntityScope::LOADS, ...array_map(fn (string $load): string => 'relatedFact.'.$load, EntityScope::LOADS)])
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->where('review_verdict', 'duplicate')
            ->get();

        foreach ($duplicates as $duplicate) {
            if ($duplicate->relatedFact !== null && $this->sources->canConfirm($duplicate->relatedFact) && EntityScope::same($duplicate, $duplicate->relatedFact)) {
                $this->sources->confirm($duplicate->relatedFact, $duplicate);
            }
        }
    }

    public function reject(DocumentVersion $version, ?User $reviewer = null): void
    {
        DB::transaction(function () use ($version, $reviewer): void {
            $this->lock($version);

            $failed = $version->currentRun?->status === RunStatus::Failed;

            if ($version->isApproved() || $version->isRejected() || (! $version->awaitsApproval() && ! $failed)) {
                throw new InvalidArgumentException('This version is not waiting for approval.');
            }

            $this->strip($version, ConfirmationResolution::Rejected, $reviewer, null);
        });
    }

    /**
     * Keep a version that was never published out for good: everything
     * derived from it and its file go, the row stays as the memory that this
     * file was turned down, so a copy sent later is not proposed again.
     */
    private function strip(DocumentVersion $version, ConfirmationResolution $resolution, ?User $reviewer, ?string $reason): void
    {
        $sectionIds = $version->sections()->pluck('id');
        $topicIds = KnowledgeTopicLink::query()
            ->where('linkable_type', 'document_section')
            ->whereIn('linkable_id', $sectionIds)
            ->pluck('topic_id')
            ->unique();

        // What was only known from it, or held against it, stands on its own.
        $this->claims->release(array_values(array_map(intval(...), KnowledgeFact::query()
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->pluck('id')
            ->all())));

        // Polymorphic, so no cascade reaches these.
        KnowledgeTopicLink::query()->where('linkable_type', 'document_section')->whereIn('linkable_id', $sectionIds)->delete();
        KnowledgeSummary::query()->where('summarizable_type', 'document_section')->whereIn('summarizable_id', $sectionIds)->delete();
        KnowledgeSummary::query()->where('summarizable_type', 'document_version')->where('summarizable_id', $version->id)->delete();
        KnowledgeFact::query()->where('document_version_id', $version->id)->delete();
        KnowledgeChunk::query()->where('source_type', 'document_version')->where('source_id', $version->id)->delete();
        DocumentSection::query()->where('document_version_id', $version->id)->delete();

        $files = array_values(array_filter([$version->path, $version->extracted_path]));
        $disk = $version->disk;

        $version->update(['rejected_at' => now(), 'rejection_reason' => $reason, 'extracted_path' => null]);

        // Its run stays, to show what was done and how it ended.
        $run = $version->currentRun()->first();

        if ($run !== null) {
            $run->status->isActive()
                ? $this->ledger->cancel($run)
                : $this->ledger->resolve($run, RunStepType::ConfirmPublish, $resolution, $reviewer, RunOutcome::Rejected);
        }

        $version->document->touch();

        DB::afterCommit(fn () => Storage::disk($disk)->delete($files));

        $this->dropEmptyAiFolders($topicIds);
    }

    /**
     * A new fact that contradicts a known one replaces it, as an approved
     * mail statement does; one left out in favour of the known one is gone by
     * now. Only a fact that still waits replaces anything: one that another
     * approval replaced in the meantime does not hold itself. And only what is
     * about the same: an exception leaves the rule as it is.
     */
    private function settleConflicts(DocumentVersion $version): void
    {
        $conflicts = KnowledgeFact::query()
            ->with([...EntityScope::LOADS, ...array_map(fn (string $load): string => 'relatedFact.'.$load, EntityScope::LOADS)])
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->whereIn('review_verdict', ['conflict', 'exception'])
            ->whereNotNull('related_fact_id')
            ->get();

        foreach ($conflicts as $fact) {
            if ($fact->relatedFact === null || ! EntityScope::same($fact, $fact->relatedFact)) {
                continue;
            }

            KnowledgeFact::query()
                ->whereKey($fact->related_fact_id)
                ->whereNotIn('status', FactStatus::gone())
                ->update(['status' => FactStatus::Expired, 'valid_until' => now()->toDateString(), 'superseded_by_id' => $fact->id]);
        }
    }

    /**
     * Folders the AI proposed for this version alone go with it.
     *
     * @param  Collection<array-key, mixed>  $topicIds
     */
    private function dropEmptyAiFolders(Collection $topicIds): void
    {
        KnowledgeTopic::query()
            ->whereKey($topicIds)
            ->where('origin', KnowledgeOrigin::Ai)
            ->where('review_status', TopicReview::New)
            ->whereDoesntHave('children')
            ->whereDoesntHave('links')
            ->delete();
    }

    private function markTopicsStale(DocumentVersion $version): void
    {
        $topicIds = KnowledgeTopicLink::query()
            ->where('linkable_type', 'document_section')
            ->whereIn('linkable_id', $version->sections()->select('id'))
            ->pluck('topic_id')
            ->unique();

        foreach (KnowledgeTopic::query()->whereKey($topicIds)->get() as $topic) {
            $this->topics->markStale($topic);
        }
    }
}
