<?php

namespace App\Jobs\Mail;

use App\Enums\AnswerRating;
use App\Enums\MailLinkPurpose;
use App\Enums\OutboundMailKind;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Models\Answer;
use App\Models\Email;
use App\Services\Knowledge\Actions\AnswerQuestion;
use App\Services\Mail\Interpretation\ReplyComposer;
use App\Services\Mail\Interpretation\ThreadReplier;
use App\Services\Mail\MailLinks;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;

/**
 * Answers the question in a mail and replies in its thread, when Howy is sure
 * enough. The answer is kept before it goes out: when sending goes wrong, a
 * retry sends that same answer, without asking the model again.
 */
class AnswerFromMail extends MailRunJob
{
    public function handle(AnswerQuestion $action, ReplyComposer $composer, ThreadReplier $replier, MailLinks $links, RunLedger $ledger, RunRecorder $steps): void
    {
        $run = $this->currentRun();
        $email = $run->email;
        $answer = Answer::query()->where('run_id', $run->id)->sole();
        $locale = (string) $answer->language;

        if ($email === null) {
            return;
        }

        $ledger->begin($run);
        $outcome = $action->answer($run, $answer, $locale, $email);

        if (in_array($outcome, [RunOutcome::Answered, RunOutcome::NotFound], true)) {
            $steps->run($run, RunStepType::Reply, function () use ($run, $email, $answer, $outcome, $locale, $composer, $replier, $links): array {
                $outbound = $outcome === RunOutcome::NotFound
                    ? $replier->reply($run, $email, $composer->notFound($answer->question, $locale), OutboundMailKind::NotFound)
                    : $replier->reply($run, $email, $composer->answer(
                        $answer->question,
                        (string) $answer->answer,
                        $answer->citations ?? [],
                        $answer->gaps,
                        $locale,
                        $this->ratingLinks($answer, $email, $locale, $replier, $links),
                    ), OutboundMailKind::Answer);

                return ['outbound_mail_id' => $outbound->id, 'status' => $outbound->status->value];
            });
        }

        $ledger->complete($run);
        $this->afterwards($email, $run);
    }

    /**
     * The links under an answer to rate it, for whom it goes to: each opens
     * the page with that choice made, and saves nothing until it is sent.
     *
     * @return array{valuable: string, partly: string, outdated: string}|null
     */
    private function ratingLinks(Answer $answer, Email $email, string $locale, ThreadReplier $replier, MailLinks $links): ?array
    {
        $recipient = $replier->recipient($email);

        if ($recipient === null) {
            return null;
        }

        $url = fn (AnswerRating $choice): string => $links->url(MailLinkPurpose::Rate, $answer->id, $recipient, $locale, ['choice' => $choice->value]);

        return [
            'valuable' => $url(AnswerRating::Valuable),
            'partly' => $url(AnswerRating::Partly),
            'outdated' => $url(AnswerRating::Outdated),
        ];
    }
}
