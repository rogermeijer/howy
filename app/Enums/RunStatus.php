<?php

namespace App\Enums;

/**
 * Where a run is. A run that set off others stands where they stand
 * (RunLedger): it is done once they are.
 */
enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';

    /** A step of it, or of a run it set off, waits for a person. */
    case ActionRequired = 'action_required';

    case Done = 'done';
    case Failed = 'failed';

    /** Replaced by a newer run, or what it worked on is gone. */
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Being processed'),
            self::ActionRequired => __('Action required'),
            self::Done => __('Processed'),
            self::Failed => __('Failed'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running], true);
    }

    /**
     * @return list<self>
     */
    public static function active(): array
    {
        return [self::Queued, self::Running];
    }
}
