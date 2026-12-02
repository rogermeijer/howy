<?php

namespace App\Jobs\Knowledge;

use App\Enums\AccountTopic;
use App\Enums\FactStatus;
use App\Enums\RunStepType;
use App\Events\AccountChanged;
use App\Models\DocumentVersion;
use App\Models\KnowledgeFact;
use App\Services\Knowledge\Entities\DocumentEntities;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Review\DocumentFit;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Runs\RunRecorder;
use Throwable;

/**
 * A document that waits is looked at again for what it is about, without
 * processing it again: the mail it came with was read again, say. What is
 * about something else now is held against that; the rest stays as it was
 * judged and chosen.
 */
class RecogniseInDocument extends KnowledgeJob
{
    public function handle(DocumentEntities $entities, FactReconciler $reconciler, DocumentFit $fit, RunRecorder $steps): void
    {
        $version = DocumentVersion::query()->with('document')->findOrFail($this->versionId);

        if (! $entities->enabled() || ! $version->awaitsApproval()) {
            return;
        }

        $run = $this->currentRun();
        $before = $this->scopes($version);

        $steps->run($run, RunStepType::Entities, fn (): array => $entities->recognise($version, $run));

        $changed = array_keys(array_diff_assoc(array_map(json_encode(...), $this->scopes($version)), array_map(json_encode(...), $before)));

        if ($changed !== []) {
            KnowledgeFact::query()
                ->whereKey($changed)
                ->update(['review_verdict' => null, 'related_fact_id' => null, 'review_explanation' => null, 'review_holds' => null, 'review_choice' => null]);

            $steps->run($run, RunStepType::Reconcile, fn (): array => $reconciler->reconcile($version));
        }

        if ($fit->canJudge()) {
            $steps->run($run, RunStepType::Fit, function () use ($version, $fit): array {
                $fit->judge($version);

                return [];
            });
        }

        AccountChanged::dispatch($version->account_id, AccountTopic::Approvals);
    }

    /**
     * It waits as it did: nothing of it depended on this.
     */
    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }
    }

    /**
     * What each of its facts is about.
     *
     * @return array<int, list<int>> by fact id
     */
    private function scopes(DocumentVersion $version): array
    {
        return KnowledgeFact::query()
            ->with(EntityScope::LOADS)
            ->where('document_version_id', $version->id)
            ->where('status', FactStatus::Proposed)
            ->get()
            ->mapWithKeys(fn (KnowledgeFact $fact): array => [$fact->id => EntityScope::ids($fact)])
            ->all();
    }
}
