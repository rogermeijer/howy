<?php

namespace App\Jobs\Contracts;

use App\Models\Run;

/**
 * A job that does (part of) the work of a run.
 */
interface WorksOnRun
{
    /**
     * The run it works on; null when there is none left to work on.
     */
    public function run(): ?Run;
}
