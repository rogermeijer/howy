<?php

namespace App\Jobs\Middleware;

use App\Jobs\Contracts\WorksOnRun;
use App\Services\Runs\CurrentRun;
use Closure;

/**
 * Runs a job as part of its run. A run that was replaced or called off while
 * its job waited in the queue is left alone.
 */
class WithinRun
{
    public function handle(WorksOnRun $job, Closure $next): mixed
    {
        $run = $job->run();

        if ($run === null || $run->isAbandoned()) {
            return null;
        }

        return app(CurrentRun::class)->during($run, fn () => $next($job));
    }
}
