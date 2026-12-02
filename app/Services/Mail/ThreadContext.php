<?php

namespace App\Services\Mail;

use App\Enums\EmailSkipReason;
use App\Enums\RunStatus;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\Email;
use App\Models\OutboundMail;
use App\Models\Statement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * The conversation before a mail: what was said, and what Howy made of it. A
 * follow-up question, a correction or a short "yes" only means something with
 * it. It is context, never a source: what is learned comes from the new mail,
 * and what is answered comes from the knowledge base.
 *
 * The thread is the mailbox's own, with the mails its headers name that came
 * in elsewhere in the account. The message it replies to is given in full,
 * the others as far as there is room, newest first; older ones by how they
 * were read. A mail the rules told Howy to leave alone stays out.
 */
class ThreadContext
{
    /** Enough of an earlier mail to follow the conversation. */
    private const int MAX_MESSAGE_CHARS = 1500;

    public function for(Email $email, MailReading $novelty): ThreadReading
    {
        $mails = $this->before($email);
        $own = $email->outbound_mail_id === null ? null : OutboundMail::query()->find($email->outbound_mail_id);
        $previous = $own !== null || $email->in_reply_to === null ? null : $this->repliedTo($email);

        // A quote not read before is history, given as a source instead.
        $text = trim((string) match (true) {
            $own !== null => $own->text,
            $previous !== null => $previous->content_text ?? $previous->body_text,
            default => $novelty->known[0]['text'] ?? null,
        });

        $gaps = $this->gaps($mails, $own, $previous);
        $earlier = trim(($text !== '' ? Str::limit($text, (int) config('knowledge.mail.context_max_chars')) : '')
            .($gaps !== null ? "\n\n<missing>{$gaps}</missing>" : ''));

        $statements = [];
        $messages = [];
        $ids = [];
        $room = (int) config('knowledge.mail.thread_max_chars');

        foreach ($mails->reverse() as $mail) {
            // Mail Howy never read (imported, say) is not read along either.
            if ($mail->readRun === null && $mail->skip_reason === null) {
                continue;
            }

            $block = $this->message($mail, $mail->is($previous), $room, $statements);

            if ($block === null) {
                continue;
            }

            $room -= mb_strlen($block);
            $messages[] = $block;
            $ids[] = $mail->id;

            if ($room <= 0) {
                break;
            }
        }

        return new ThreadReading(
            $earlier !== '' ? $earlier : null,
            $messages === [] ? null : implode("\n", array_reverse($messages)),
            array_reverse($ids),
            $statements,
        );
    }

    /**
     * Earlier mails of the thread Howy has yet to read, or is still working
     * on: reading this one first would read it without them. Documents and
     * people it waits for take too long to wait for.
     */
    public function isWaitingFor(Email $email): bool
    {
        $since = now()->subMinutes((int) config('knowledge.mail.thread_wait_minutes'));

        return $this->before($email)
            ->filter(fn (Email $mail): bool => $mail->created_at?->isAfter($since) ?? false)
            ->contains(fn (Email $mail): bool => $mail->awaitsReading()
                || ($mail->readRun !== null && $mail->readRun->status->isActive() && $mail->readRun->worked_at === null)
                || in_array($mail->answerRun?->status, RunStatus::active(), true)
                || in_array($mail->learnRun?->status, RunStatus::active(), true));
    }

    /**
     * The message its In-Reply-To names, whenever it came in.
     */
    private function repliedTo(Email $email): ?Email
    {
        return Email::query()
            ->with(['readRun.reading', 'answerRun.answer'])
            ->where('mailbox_id', $email->mailbox_id)
            ->where('message_id_header', $email->in_reply_to)
            ->first();
    }

    /**
     * The mails of the conversation before this one, oldest first.
     *
     * @return Collection<int, Email>
     */
    private function before(Email $email): Collection
    {
        preg_match_all('/<[^<>\s]+>/', ($email->in_reply_to ?? '').' '.($email->header('References') ?? ''), $named);

        return Email::query()
            ->with(['readRun.reading', 'answerRun.answer', 'learnRun.statements', 'attachmentDecisions.documentVersion.document'])
            ->whereKeyNot($email->id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->whereNotNull('provider_thread_id')
                    ->where('mailbox_id', $email->mailbox_id)
                    ->where('provider_thread_id', $email->provider_thread_id))
                ->when($named[0] !== [], fn (Builder $query) => $query->orWhereIn('message_id_header', array_values(array_unique($named[0])))))
            ->where(fn (Builder $query) => $query
                ->whereNull('skip_reason')
                ->orWhereNotIn('skip_reason', [EmailSkipReason::SenderNotAllowed, EmailSkipReason::OwnMail, EmailSkipReason::Automated]))
            ->when($email->received_at !== null, fn (Builder $query) => $query->where('received_at', '<=', $email->received_at))
            ->orderBy('received_at')
            ->orderBy('id')
            ->get()
            // The same mail through two mailboxes is one message of the conversation.
            ->unique(fn (Email $mail): string => $mail->message_id_header ?? "email-{$mail->id}")
            ->values();
    }

    /**
     * One earlier mail: what it said and what Howy made of it. Without room
     * for its text, how it was read.
     *
     * @param  array<string, Statement>  $statements
     */
    private function message(Email $mail, bool $isReplied, int $room, array &$statements): ?string
    {
        $text = trim((string) ($mail->content_text ?? $mail->body_text ?? ''));
        $summary = $mail->readRun?->reading?->summary;

        $said = match (true) {
            // Given in full already.
            $isReplied => null,
            $text !== '' && mb_strlen($text) <= $room => Str::limit($text, self::MAX_MESSAGE_CHARS),
            default => $summary,
        };

        $did = $this->did($mail, $statements);

        if ($said === null && $did === []) {
            return null;
        }

        return '<message from="'.e($mail->from_name ?? '').'"'
            .($mail->sent_at !== null ? ' date="'.$mail->sent_at->toDateString().'"' : '')
            .($isReplied ? ' replied_to="true"' : '').">\n"
            .implode("\n", array_filter([$said, ...$did]))."\n</message>";
    }

    /**
     * What Howy did with it: answered, learned, or filed.
     *
     * @param  array<string, Statement>  $statements
     * @return list<string>
     */
    private function did(Email $mail, array &$statements): array
    {
        $lines = [];
        $answer = $mail->answerRun?->answer;

        if ($answer !== null) {
            $lines[] = '<asked>'.$answer->question.'</asked>';
            $lines[] = $answer->answer !== null ? '<answered>'.Str::limit($answer->answer, 500).'</answered>' : '<not_found/>';
        }

        foreach ($mail->learnRun->statements ?? [] as $statement) {
            $standing = $this->standing($statement);

            if ($standing === null) {
                continue;
            }

            $id = 'E'.$statement->id;
            $statements[$id] = $statement;
            $lines[] = "<statement id=\"{$id}\" state=\"{$standing}\">{$statement->statement}</statement>";
        }

        foreach ($mail->attachmentDecisions as $attachment) {
            $title = $attachment->documentVersion?->document->title;

            if ($title !== null) {
                $lines[] = '<document>'.$title.'</document>';
            }
        }

        return $lines;
    }

    private function standing(Statement $statement): ?string
    {
        return match (true) {
            $statement->review === StatementReviewStatus::Pending => 'waiting',
            $statement->review === StatementReviewStatus::Approved => 'approved',
            $statement->review === StatementReviewStatus::Rejected => 'rejected',
            $statement->verdict === StatementVerdict::Duplicate => 'known',
            default => null,
        };
    }

    /**
     * What the knowledge base was last found to be missing in the thread.
     *
     * @param  Collection<int, Email>  $mails
     */
    private function gaps(Collection $mails, ?OutboundMail $own, ?Email $previous): ?string
    {
        $direct = $own?->email?->answerRun?->answer->gaps ?? $previous?->answerRun?->answer->gaps;

        return $direct ?? $mails->reverse()
            ->map(fn (Email $mail): ?string => $mail->answerRun?->answer->gaps)
            ->first(fn (?string $gaps): bool => $gaps !== null);
    }
}
