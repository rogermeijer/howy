<?php

namespace App\Enums;

/**
 * Where a conversation in the inbox came from. A chat over MCP will be one
 * more case here.
 */
enum InboxSource: string
{
    case Mail = 'mail';
    case Upload = 'upload';

    /** Started by someone in the app: finding what is known, correcting what it is about. */
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Mail => __('Mail'),
            self::Upload => __('Uploaded'),
            self::Manual => __('Started by hand'),
        };
    }
}
