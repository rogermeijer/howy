<?php

namespace App\Enums;

/**
 * What set a run off. A chat or an MCP call will be one more case here.
 */
enum RunTrigger: string
{
    case Mail = 'mail';
    case Upload = 'upload';

    /** A file that came with a mail. */
    case Attachment = 'attachment';

    /** The history of a mail thread, filed as a document. */
    case Thread = 'thread';

    /** Someone ran it again. */
    case Manual = 'manual';

    /** The app itself: what a version was held against has changed. */
    case System = 'system';

    /** An administrator, on the page of a client, a project or a kind. */
    case Entity = 'entity';

    public function label(): string
    {
        return match ($this) {
            self::Mail => __('Email'),
            self::Upload => __('Uploaded'),
            self::Attachment => __('Attachment'),
            self::Thread => __('Email thread'),
            self::Manual => __('Run again'),
            self::System => __('Automatic'),
            self::Entity => __('Started by hand'),
        };
    }
}
