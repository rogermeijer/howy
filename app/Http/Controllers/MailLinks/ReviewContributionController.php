<?php

namespace App\Http\Controllers\MailLinks;

use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Http\Controllers\Controller;
use App\Models\Email;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Mail\Interpretation\SenderFeedback;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response;

/**
 * What Howy took from a mail, for its sender to look over, from the button in
 * Saved! (04): per statement keep it, take it back, or say it is not right.
 * SenderFeedback says what follows from each.
 */
class ReviewContributionController extends Controller
{
    use RendersMailLinkPages;

    public function show(Request $request): Response
    {
        if ($this->link($request)->expired()) {
            return $this->expiredPage($request);
        }

        $email = $this->email($request);

        return $this->page($request, 'mail-links/review', [
            'subject' => $email->subject,
            'statements' => $this->run($email)->statements()
                ->whereIn('verdict', StatementVerdict::adding())
                ->get()
                // Corrected by a later mail of the thread: not theirs to judge any more.
                ->reject(fn (Statement $statement): bool => $statement->review === StatementReviewStatus::Replaced)
                ->map(fn (Statement $statement): array => [
                    'id' => $statement->id,
                    'statement' => $statement->statement,
                    'review' => $statement->review?->value,
                    'bySender' => $statement->by_sender,
                    'request' => $statement->sender_requested_at === null ? null : [
                        'choice' => $statement->sender_choice,
                        'correction' => $statement->sender_correction,
                    ],
                ])
                ->values()
                ->all(),
            'saved' => (bool) $request->session()->get('mail-link.saved'),
        ]);
    }

    public function store(Request $request, SenderFeedback $feedback): RedirectResponse
    {
        if ($this->link($request)->expired()) {
            return back();
        }

        $email = $this->email($request);
        $data = $request->validate([
            'requests' => ['present', 'array'],
            'requests.*.choice' => ['required', Rule::in(['keep', 'withdraw', 'correct'])],
            'requests.*.correction' => ['nullable', 'string', 'max:1000', 'required_if:requests.*.choice,correct'],
        ]);

        $requests = [];

        foreach ($data['requests'] as $id => $request) {
            if ($request['choice'] !== 'keep') {
                $requests[(int) $id] = [
                    'choice' => $request['choice'],
                    'correction' => $request['choice'] === 'correct' ? trim((string) $request['correction']) : null,
                ];
            }
        }

        $feedback->record($this->run($email), $requests);

        return back()->with('mail-link.saved', true);
    }

    /**
     * The mail the link is for, through the account's scope.
     */
    private function email(Request $request): Email
    {
        return Email::query()->with('learnRun')->findOrFail($this->link($request)->recordId);
    }

    /**
     * The run that learned from it.
     */
    private function run(Email $email): Run
    {
        abort_if($email->learnRun === null, 404);

        return $email->learnRun;
    }
}
