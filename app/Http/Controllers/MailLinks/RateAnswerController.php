<?php

namespace App\Http\Controllers\MailLinks;

use App\Enums\AnswerRating;
use App\Http\Controllers\Controller;
use App\Models\Answer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response;

/**
 * Rating an answer Howy gave, from the links under it (05). Each link opens
 * this page with its choice made; nothing is saved until it is sent, because
 * link scanners in mail (Outlook's Safe Links, say) open every link.
 */
class RateAnswerController extends Controller
{
    use RendersMailLinkPages;

    public function show(Request $request): Response
    {
        if ($this->link($request)->expired()) {
            return $this->expiredPage($request);
        }

        $answer = $this->answer($request);

        return $this->page($request, 'mail-links/rate', [
            'question' => $answer->question,
            'answer' => $answer->answer,
            'choice' => AnswerRating::tryFrom($request->string('choice')->toString())->value ?? $answer->rating?->value,
            'note' => $answer->rating_note,
            'rated' => $answer->rated_at !== null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($this->link($request)->expired()) {
            return back();
        }

        $answer = $this->answer($request);
        $data = $request->validate([
            'rating' => ['required', Rule::enum(AnswerRating::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $answer->forceFill([
            'rating' => $data['rating'],
            'rating_note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            'rated_at' => now(),
        ])->save();

        return back();
    }

    /**
     * The answer the link is for, through the account's scope.
     */
    private function answer(Request $request): Answer
    {
        return Answer::query()->whereKey($this->link($request)->recordId)->whereNotNull('answer')->firstOrFail();
    }
}
