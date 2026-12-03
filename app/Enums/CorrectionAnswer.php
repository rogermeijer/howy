<?php

namespace App\Enums;

/**
 * What a person says of knowledge Howy took to be about something.
 */
enum CorrectionAnswer: string
{
    /** About another client, project and so on. */
    case Other = 'other';

    /** About the whole organisation. */
    case Company = 'company';

    /** It does not belong here: ignored. */
    case Outside = 'outside';

    /** Ignored before, and it counts again. */
    case Restore = 'restore';
}
