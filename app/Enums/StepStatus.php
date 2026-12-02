<?php

namespace App\Enums;

enum StepStatus: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /** Waits for someone to confirm. */
    case Waiting = 'waiting';
}
