<?php

namespace App\Http\Controllers;

use App\Models\Email;
use App\Models\Statement;
use App\Services\Mail\Interpretation\SenderFeedback;
use App\Services\Mail\Interpretation\StatementReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Approve or reject what a mail would add to or change in the knowledge base.
 *
 * Scoped bindings, so another account's email, or another mail's statement,
 * 404s before anything is decided.
 */
class EmailStatementController extends Controller
{
    public function approve(Request $request, Email $email, Statement $statement, StatementReview $review): RedirectResponse
    {
        return $this->decide(fn () => $review->approve($statement, $request->user()), __('Added to the knowledge base.'));
    }

    public function reject(Request $request, Email $email, Statement $statement, StatementReview $review): RedirectResponse
    {
        return $this->decide(fn () => $review->reject($statement, $request->user()), __('Kept out of the knowledge base.'));
    }

    /**
     * The sender's request about a statement, dealt with.
     */
    public function handled(Request $request, Email $email, Statement $statement, SenderFeedback $feedback): RedirectResponse
    {
        $feedback->handle($statement, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Marked as done.')]);

        return back();
    }

    private function decide(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (InvalidArgumentException) {
            abort(409, __('This statement is not waiting for review.'));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
