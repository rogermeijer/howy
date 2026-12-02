<?php

namespace App\Enums;

/**
 * What a person decided on a statement that would change the knowledge base.
 * A statement that changes nothing has none.
 */
enum StatementReviewStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** A later mail of the thread corrected it before anyone decided. */
    case Replaced = 'replaced';
}
