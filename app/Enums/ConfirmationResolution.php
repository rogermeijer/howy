<?php

namespace App\Enums;

/**
 * How a step that waited for someone to confirm was settled.
 */
enum ConfirmationResolution: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** Some of it approved, some of it not. */
    case Mixed = 'mixed';

    /** Dealt with: nothing to approve in it. */
    case Handled = 'handled';

    /** Nobody decides any more: the run was replaced. */
    case Withdrawn = 'withdrawn';
}
