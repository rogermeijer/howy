<?php

namespace App\Enums;

/**
 * The standing of an atomic claim. Core facts come from core documents and are
 * what incoming mails get checked against; expired facts are kept for history.
 */
enum FactStatus: string
{
    case Core = 'core';
    case Supplementary = 'supplementary';
    case Expired = 'expired';

    /** Taken from mail and waiting for someone to approve it; not searched. */
    case Proposed = 'proposed';

    /** Someone said it does not belong here: kept and shown, counted nowhere, can be put back. */
    case Ignored = 'ignored';

    public function label(): string
    {
        return match ($this) {
            self::Core => 'Core',
            self::Supplementary => 'Supplementary',
            self::Expired => 'Expired',
            self::Proposed => 'Proposed',
            self::Ignored => 'Ignored',
        };
    }

    /**
     * What counts: searched, answered from, held against what comes in.
     *
     * @return list<self>
     */
    public static function live(): array
    {
        return [self::Core, self::Supplementary];
    }

    /**
     * Kept, but no longer counted: replaced, or set aside by a person.
     *
     * @return list<self>
     */
    public static function gone(): array
    {
        return [self::Expired, self::Ignored];
    }
}
