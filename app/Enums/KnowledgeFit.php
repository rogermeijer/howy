<?php

namespace App\Enums;

/**
 * Whether a document belongs in the knowledge base it was shared with.
 */
enum KnowledgeFit: string
{
    case Fits = 'fits';

    /** It may have to do with the organisation, but that is not clear. */
    case Doubtful = 'doubtful';

    /** It is about something else, such as another organisation. */
    case Misfit = 'misfit';

    public function label(): string
    {
        return match ($this) {
            self::Fits => __('Fits the knowledge base'),
            self::Doubtful => __('May not belong here'),
            self::Misfit => __('Probably does not belong here'),
        };
    }
}
