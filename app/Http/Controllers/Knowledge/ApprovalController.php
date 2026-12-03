<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\RunKind;
use App\Http\Controllers\Controller;
use App\Models\KnowledgeCorrection;
use App\Services\Knowledge\Entities\CorrectionPresenter;
use App\Services\Knowledge\Review\ApprovalQueue;
use App\Services\Knowledge\Review\Contribution\Contribution;
use App\Services\Knowledge\Review\Contribution\ContributionClaims;
use App\Services\Knowledge\Review\Contribution\ContributionPresenter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What waits for an administrator, one row per mail or upload. Nothing is
 * decided here: each leads to its own page (ContributionController).
 */
class ApprovalController extends Controller
{
    public function index(ApprovalQueue $queue, ContributionPresenter $presenter, CorrectionPresenter $corrections): Response
    {
        return Inertia::render('knowledge/approvals', [
            'contributions' => $queue->contributions()
                ->map(fn (Contribution $contribution): array => $contribution->root->kind === RunKind::Correct
                    ? $corrections->row(KnowledgeCorrection::query()->with(['run', 'createdBy'])->where('run_id', $contribution->root->id)->firstOrFail())
                    : $presenter->row($contribution, ContributionClaims::of($contribution)))
                ->sortByDesc('at')
                ->values()
                ->all(),
        ]);
    }
}
