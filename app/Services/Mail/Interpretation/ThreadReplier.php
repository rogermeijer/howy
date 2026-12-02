<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Enums\OutboundSkipReason;
use App\Mail\Content\RenderedMail;
use App\Models\Email;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Services\Gmail\GmailMessageParser;
use App\Services\Mail\HowyMailer;
use Illuminate\Support\Facades\DB;

/**
 * Replies to a mail in its own thread, from the mailbox it came in on, to the
 * sender and only to whom the mailbox's rules allow, through HowyMailer like
 * every mail Howy sends. A blocked, waiting or failed reply is kept in the
 * mail log, so the answer is never lost.
 */
class ThreadReplier
{
    public function __construct(
        private readonly GmailMessageParser $parser,
        private readonly HowyMailer $mailer,
    ) {}

    /**
     * Answer the sender (Reply-To when set, else From), with everyone else
     * the mail was addressed or copied to in CC, so they see Howy has it.
     */
    public function reply(Run $run, Email $email, ComposedReply $body, OutboundMailKind $kind): OutboundMail
    {
        $recipient = $this->recipient($email);

        return $this->deliver($run, $email, $kind, $recipient, $body, $this->copiedOn($email, $recipient));
    }

    /**
     * Everyone else on a mail, To and CC, without the sender, the reply's
     * recipient and the mailbox: who a reply to all copies in.
     *
     * @return list<string>
     */
    public function copiedOn(Email $email, ?string $recipient): array
    {
        $exclude = array_filter([
            strtolower((string) $email->from_email),
            strtolower((string) $recipient),
            strtolower((string) $email->mailbox?->email_address),
        ]);

        return array_values(array_unique(array_filter(
            array_map(fn (array $address): string => strtolower($address['email']), [...($email->to ?? []), ...($email->cc ?? [])]),
            fn (string $address): bool => $address !== '' && ! in_array($address, $exclude, true),
        )));
    }

    /**
     * Send to the recipient when the rules allow it, copying in those of $cc
     * they allow too. Not allowed, the reply is logged as held back, and
     * nobody is copied. Whatever run asks, one mail is answered once: a reply
     * that went out is not sent again, and one that waits for its mailbox
     * goes as it was written.
     *
     * @param  list<string>  $cc
     */
    private function deliver(Run $run, Email $email, OutboundMailKind $kind, ?string $recipient, ComposedReply $body, array $cc): OutboundMail
    {
        $outbound = DB::transaction(function () use ($run, $email, $kind, $recipient, $body, $cc): OutboundMail {
            // One run at a time looks at what was sent for this mail.
            Email::query()->whereKey($email->id)->lockForUpdate()->first(['id']);

            return $this->alreadySent($email, $kind) ?? $this->log($run, $email, $kind, $recipient, $body, $cc);
        });

        return $outbound->status === OutboundMailStatus::Pending ? $this->mailer->deliver($outbound) : $outbound;
    }

    /**
     * An answer and "no answer found" are one reply; a conflict is another.
     */
    private function alreadySent(Email $email, OutboundMailKind $kind): ?OutboundMail
    {
        return OutboundMail::query()
            ->where('email_id', $email->id)
            ->whereIn('kind', $kind === OutboundMailKind::Conflict ? [$kind] : [OutboundMailKind::Answer, OutboundMailKind::NotFound])
            ->whereIn('status', [OutboundMailStatus::Sent, OutboundMailStatus::Pending])
            ->latest('id')
            ->first();
    }

    /**
     * @param  list<string>  $cc
     */
    private function log(Run $run, Email $email, OutboundMailKind $kind, ?string $recipient, ComposedReply $body, array $cc): OutboundMail
    {
        $mailbox = $email->mailbox;
        $allowed = $mailbox !== null && $recipient !== null && $mailbox->maySendTo($recipient);
        $copied = $allowed ? array_values(array_filter($cc, fn (string $address): bool => $mailbox->maySendTo($address))) : [];

        return $this->mailer->logReply($email, $kind, (string) $recipient, $copied, new RenderedMail('', $body->html, $body->text), $run, match (true) {
            $mailbox === null => OutboundSkipReason::NoMailbox,
            $recipient === null => OutboundSkipReason::NoRecipient,
            default => null,
        });
    }

    /**
     * Who the reply goes to: Reply-To when the sender set one, else From.
     */
    public function recipient(Email $email): ?string
    {
        $replyTo = $email->header('Reply-To');
        $address = $replyTo !== null ? ($this->parser->addresses($replyTo)[0]['email'] ?? null) : null;

        return $address ?? $email->from_email;
    }
}
