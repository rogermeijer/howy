<?php

namespace App\Services\Knowledge\Ai\Batch;

use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Contracts\Agent;

/**
 * One prompt among several: in a batch, or sent together with others
 * (AiGateway::structuredMany). The custom id comes back with its result,
 * which is the only way to match results (they arrive in any order).
 */
final readonly class BatchRequest
{
    public function __construct(
        public string $customId,
        public Agent $agent,
        public string $prompt,
        public string $step,
        /** What the call is for, where the requests are not all for the same. */
        public ?Model $subject = null,
    ) {}
}
