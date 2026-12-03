<?php

namespace App\Enums;

/**
 * What became of a mail attachment. New and known attachments point at the
 * document version they are; the others say why they were left out.
 */
enum AttachmentDecision: string
{
    /** Taken in as a new document (or version), waiting for approval. */
    case New = 'new';

    /** Already in the knowledge base: the mail is added as one more source. */
    case Known = 'known';

    /**
     * Known, but kept out: in the knowledge base it is not. Never stored; a
     * file that is taken in again is no longer it (EmailAttachment::standing).
     */
    case Rejected = 'rejected';

    /** Judged not to be knowledge: an invoice, a CV, a logo. */
    case Ignored = 'ignored';

    case Unsupported = 'unsupported';
    case TooLarge = 'too_large';

    /** An image too small to hold anything: a logo, an icon. */
    case Decorative = 'decorative';

    /** A mail attached to the mail, read as forwarded history instead. */
    case Forwarded = 'forwarded';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::New => __('Taken in'),
            self::Known => __('Already in the knowledge base'),
            self::Rejected => __('Rejected before'),
            self::Ignored => __('Not added'),
            self::Unsupported => __('Cannot be read'),
            self::TooLarge => __('Too large'),
            self::Decorative => __('Image too small to read'),
            self::Forwarded => __('Read as forwarded mail'),
            self::Failed => __('Could not be fetched'),
        };
    }
}
