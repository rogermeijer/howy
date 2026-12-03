<?php

namespace App\Services\Knowledge\Ai\Agents\Concerns;

use Laravel\Ai\Enums\Lab;

/**
 * How much an agent thinks before it answers is set per agent in
 * knowledge.llm.effort, for the providers that let us say (OpenAI). An agent
 * that is not named there is left to the provider.
 */
trait ThinksAsConfigured
{
    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $this->effortOptions($provider);
    }

    /**
     * @return array<string, mixed>
     */
    protected function effortOptions(Lab|string $provider): array
    {
        $effort = config('knowledge.llm.effort.'.class_basename(static::class));

        return ($provider === Lab::OpenAI || $provider === 'openai') && is_string($effort) && $effort !== ''
            ? ['reasoning' => ['effort' => $effort]]
            : [];
    }
}
