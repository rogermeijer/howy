<?php

namespace App\Enums;

use App\Models\OutboundMail;

/**
 * Where the reply to a mail is, as its entry in the mail log tells.
 */
enum ReplyStatus: string
{
    /** No reply was needed. */
    case None = 'none';

    case Sent = 'sent';

    /** Not sent yet: the mailbox is not connected. It goes once it is again. */
    case Waiting = 'waiting';

    /** The mailbox's rules do not allow replying to the sender, or replies are off. */
    case Blocked = 'blocked';

    case Failed = 'failed';

    public static function of(?OutboundMail $mail): self
    {
        return match ($mail?->status) {
            null => self::None,
            OutboundMailStatus::Sent => self::Sent,
            OutboundMailStatus::Pending => self::Waiting,
            OutboundMailStatus::Failed => self::Failed,
            OutboundMailStatus::Skipped => $mail->skip_reason === OutboundSkipReason::NoMailbox ? self::Failed : self::Blocked,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::None => __('No reply'),
            self::Sent => __('Reply sent'),
            self::Waiting => __('Reply waits for the mailbox'),
            self::Blocked => __('Reply blocked by the mailbox rules'),
            self::Failed => __('Reply failed'),
        };
    }
}
