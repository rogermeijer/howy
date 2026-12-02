<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\Knowledge\Review\DocumentReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Leave out a version that could not be processed. One that was is decided on
 * with everything that came along with it (ContributionController).
 *
 * Scoped bindings, so another account's version — or another document's —
 * 404s before anything is decided.
 */
class DocumentReviewController extends Controller
{
    public function reject(Request $request, Document $document, DocumentVersion $version, DocumentReview $review): RedirectResponse
    {
        try {
            abort_unless($version->currentRun?->status === RunStatus::Failed, 409, __('This version did not fail.'));

            $review->reject($version, $request->user());
        } catch (InvalidArgumentException) {
            abort(409, __('This version did not fail.'));
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Version :version of :title is kept out of the knowledge base.', ['version' => $version->version_number, 'title' => $document->title]),
        ]);

        return back();
    }
}
