<?php

namespace App\Enums;

/**
 * Why Howy did not read a mail. Decided before anything is sent to a model,
 * so a mail skipped has no run: the reason is all there is.
 */
enum EmailSkipReason: string
{
    /** Sent by the mailbox itself. */
    case OwnMail = 'own_mail';

    /** An auto-reply, a mailing list, bulk mail. */
    case Automated = 'automated';

    /** The mailbox's rules do not let Howy do anything with the sender's mail. */
    case SenderNotAllowed = 'sender_not_allowed';

    /** Howy only answers the sender, and was only copied. */
    case CopiedNotLearning = 'copied_not_learning';

    /** The same mail was read through another of the account's mailboxes. */
    case ReadElsewhere = 'read_elsewhere';

    /** It only repeats what was read before. */
    case NothingNew = 'nothing_new';

    case NoAiProvider = 'no_ai_provider';

    /** From before reasons were kept. */
    case NotRead = 'not_read';

    public function label(): string
    {
        return match ($this) {
            self::OwnMail => __('Sent by the mailbox itself.'),
            self::Automated => __('An automated email or a mailing list.'),
            self::SenderNotAllowed => __('The sender is outside the rules of this mailbox.'),
            self::CopiedNotLearning => __('Howy only answers this sender, and was only copied on this mail.'),
            self::ReadElsewhere => __('This mail was already read through another mailbox.'),
            self::NothingNew => __('Nothing new: this mail only repeats what is already known.'),
            self::NoAiProvider => __('Reading mail is not set up yet.'),
            self::NotRead => __('Not read.'),
        };
    }
}
