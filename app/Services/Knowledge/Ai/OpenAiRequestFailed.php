<?php

namespace App\Services\Knowledge\Ai;

use RuntimeException;

/**
 * The provider turned a request down. Too many at once and a fault on their
 * side pass; the rest will fail again the same way.
 */
class OpenAiRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public function passes(): bool
    {
        return $this->status === 429 || $this->status >= 500;
    }
}
