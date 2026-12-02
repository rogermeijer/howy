<?php

namespace App\Enums;

/**
 * What a name in a mail or document turns out to be.
 */
enum MentionAnswer: string
{
    /** One the account keeps track of already. */
    case Existing = 'existing';

    /** One it does not know yet: approving creates it. */
    case New = 'new';

    /** Ourselves: it is about the whole organisation. */
    case Own = 'own';

    /** Another organisation that has nothing to do with us: what is about it stays out. */
    case Outside = 'outside';

    /** Nothing the account keeps track of: it is about the whole organisation. */
    case None = 'none';

    /**
     * What is about it is about something in particular.
     */
    public function isEntity(): bool
    {
        return in_array($this, [self::Existing, self::New], true);
    }
}
