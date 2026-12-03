<?php

namespace App\Enums;

/**
 * An archived entity keeps everything, and is only thought of when its name or
 * identifier is literally there.
 */
enum EntityStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}
