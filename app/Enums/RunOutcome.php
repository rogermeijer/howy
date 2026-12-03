<?php

namespace App\Enums;

/**
 * What came of a run.
 */
enum RunOutcome: string
{
    /** A question, answered from the knowledge base. */
    case Answered = 'answered';

    /** A question the knowledge base has no answer to. */
    case NotFound = 'not_found';

    /**
     * A question to someone else; Howy suggested an answer to them. No longer
     * produced (copied, Howy answers nothing), kept for mail read before.
     */
    case Suggested = 'suggested';

    /** A question with an answer not sure enough to send; it is kept, not sent. */
    case Unsure = 'unsure';

    /** Something new, proposed for the knowledge base. */
    case Added = 'added';

    /** The knowledge base already held it. */
    case Duplicate = 'duplicate';

    /** It contradicts the knowledge base; held for review. */
    case Conflict = 'conflict';

    /** Proposed, and an administrator let it in. */
    case Published = 'published';

    /** Kept out of the knowledge base. */
    case Rejected = 'rejected';

    /** A later mail of the thread corrected all of it before anyone decided. */
    case Replaced = 'replaced';

    /** Something known already turned out to be about a client, a project and so on. */
    case Linked = 'linked';

    /** What something is about was corrected, or it was put back. */
    case Corrected = 'corrected';

    /** Nothing to answer or add. */
    case NoAction = 'no_action';

    public function label(): string
    {
        return match ($this) {
            self::Answered => __('Answered'),
            self::NotFound => __('No answer found'),
            self::Suggested => __('Answer suggested'),
            self::Unsure => __('Not sure enough to answer'),
            self::Added => __('Proposed for the knowledge base'),
            self::Duplicate => __('Already known'),
            self::Conflict => __('Conflict'),
            self::Published => __('Added to the knowledge base'),
            self::Rejected => __('Kept out of the knowledge base'),
            self::Replaced => __('Corrected by a later email'),
            self::Linked => __('Linked'),
            self::Corrected => __('Corrected'),
            self::NoAction => __('No action'),
        };
    }
}
