<?php

namespace App\Services\Runs;

use App\Models\Run;
use Closure;

/**
 * The run whose work is being done right now, so whatever happens inside it
 * (an AI call, a mail sent) can say which run it was for.
 *
 * Bound as a scoped instance, like the tenant context: a job never inherits
 * the run of the one before it. A job that runs inside another, as they do on
 * the sync queue, hands the outer run back when it is done.
 */
class CurrentRun
{
    private ?Run $run = null;

    public function get(): ?Run
    {
        return $this->run;
    }

    public function id(): ?int
    {
        return $this->run?->id;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function during(Run $run, Closure $work): mixed
    {
        $outer = $this->run;
        $this->run = $run;

        try {
            return $work();
        } finally {
            $this->run = $outer;
        }
    }
}
