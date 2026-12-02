<?php

namespace App\Jobs\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * For a unique job. Being unique takes a lock the moment it is dispatched, and
 * with the cache in the database a lock that is taken already is a failed
 * insert: inside a transaction that ends the whole transaction on PostgreSQL.
 * So it is dispatched once everything is committed, as the account it was
 * asked for.
 */
trait DispatchesOnCommit
{
    public static function dispatchOnCommit(mixed ...$arguments): void
    {
        $job = new self(...$arguments);

        DB::afterCommit(function () use ($job): void {
            dispatch($job);
        });
    }
}
