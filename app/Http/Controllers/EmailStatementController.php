<?php

namespace App\Http\Controllers;

use App\Models\Email;
use App\Models\Statement;
use App\Services\Mail\Interpretation\SenderFeedback;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * What a sender asked to change about what Howy took from their mail, dealt
 * with by hand. What a mail would add is decided on with the rest of what it
 * brought (ContributionController).
 *
 * Scoped bindings, so another account's email, or another mail's statement,
 * 404s before anything is decided.
 */
class EmailStatementController extends Controller
{
    public function handled(Request $request, Email $email, Statement $statement, SenderFeedback $feedback): RedirectResponse
    {
        $feedback->handle($statement, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Marked as done.')]);

        return back();
    }
}
