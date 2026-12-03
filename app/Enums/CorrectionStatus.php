<?php

namespace App\Enums;

/**
 * Where a correction stands: knowledge counts somewhere new only once it is
 * held against what holds there, and someone decided where it contradicts.
 */
enum CorrectionStatus: string
{
    /** Held against what holds where it goes. */
    case Judging = 'judging';

    /** It contradicts something there: on the check page. */
    case Waiting = 'waiting';

    case Applied = 'applied';

    /** Kept as it was: decided so, or replaced by a later correction. */
    case Dropped = 'dropped';

    public function isOpen(): bool
    {
        return $this === self::Judging || $this === self::Waiting;
    }
}
