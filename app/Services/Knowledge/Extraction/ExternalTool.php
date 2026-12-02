<?php

namespace App\Services\Knowledge\Extraction;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Runs a program over a file someone sent. Always as a list of arguments,
 * never through a shell, and without our environment: a program that reads
 * files of strangers has no use for our keys.
 */
class ExternalTool
{
    /** What a program needs to run at all. */
    private const array KEPT = ['PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL', 'LC_CTYPE'];

    /**
     * @param  list<string>  $command
     */
    public function run(array $command, int $timeout): ProcessResult
    {
        return Process::timeout($timeout)->env($this->environment())->run($command);
    }

    /**
     * Everything the process would inherit, taken away but for what it needs.
     *
     * @return array<string, false>
     */
    private function environment(): array
    {
        $inherited = array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]);

        return array_fill_keys(array_diff(array_map(strval(...), $inherited), self::KEPT), false);
    }
}
