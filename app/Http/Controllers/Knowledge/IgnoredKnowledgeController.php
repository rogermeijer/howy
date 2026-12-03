<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\CorrectionStatus;
use App\Enums\FactStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Services\Knowledge\Entities\KnowledgeCorrections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * What does not belong here is set aside: kept and shown, counted nowhere.
 * Putting it back is held against what holds now first.
 *
 * Typed bindings, so another account's fact or document 404s.
 */
class IgnoredKnowledgeController extends Controller
{
    public function __construct(private readonly KnowledgeCorrections $corrections) {}

    public function ignoreFact(Request $request, KnowledgeFact $fact): RedirectResponse
    {
        abort_unless(in_array($fact->status, FactStatus::live(), true), 409);

        $this->corrections->ignore($fact, $request->user());

        return $this->ignored();
    }

    public function restoreFact(Request $request, KnowledgeFact $fact): RedirectResponse
    {
        abort_unless($fact->isIgnored(), 409);

        return $this->restored($this->corrections->restore($fact, $request->user()));
    }

    public function ignoreDocument(Request $request, Document $document): RedirectResponse
    {
        abort_if($document->isIgnored() || $document->current_version_id === null, 409);

        $this->corrections->ignore($document, $request->user());

        return $this->ignored();
    }

    public function restoreDocument(Request $request, Document $document): RedirectResponse
    {
        abort_unless($document->isIgnored(), 409);

        return $this->restored($this->corrections->restore($document, $request->user()));
    }

    private function ignored(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ignored: it counts nowhere now. You can put it back.')]);

        return back();
    }

    private function restored(KnowledgeCorrection $correction): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $correction->status === CorrectionStatus::Applied
            ? __('It counts again.')
            : __('Howy first holds it against what is known now. Where something contradicts it, you decide on the check page.')]);

        return back();
    }
}
