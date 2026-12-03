<?php

namespace App\Services\Knowledge\Ai;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\ObjectSchema;
use RuntimeException;
use Throwable;

/**
 * OpenAI's Responses API, spoken directly: for the requests the laravel/ai
 * package cannot make, several at once and a whole batch. The request is the
 * one the package would send (instructions as the system message, the prompt
 * as the user's, the agent's schema and options), so a call gives the same
 * whichever way it goes.
 *
 * Used by the AiGateway and the batch runner only.
 */
class OpenAiResponses
{
    /**
     * @return array<string, mixed>
     */
    public function body(Agent $agent, string $prompt, string $model): array
    {
        $body = [
            'model' => $model,
            'input' => [
                ['role' => 'system', 'content' => (string) $agent->instructions()],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $prompt]]],
            ],
        ];

        if ($agent instanceof HasStructuredOutput) {
            $strict = Strict::isAppliedTo($agent);
            $schema = (new ObjectSchema($agent->schema(new JsonSchemaTypeFactory), strict: $strict))->toSchema();

            $body['text'] = ['format' => [
                'type' => 'json_schema',
                'name' => $schema['name'] ?? 'schema_definition',
                'schema' => Arr::except($schema, ['name']),
                'strict' => $strict,
            ]];
        }

        if ($agent instanceof HasProviderOptions) {
            $body = [...$body, ...$agent->providerOptions(Lab::OpenAI)];
        }

        if (filter_var(config('ai.providers.openai.store', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false) {
            $body['store'] = false;
        }

        return PromptCache::apply($body);
    }

    /**
     * Send requests, at most so many at a time. What comes back per key is the
     * decoded response, or what went wrong.
     *
     * @param  array<string, array<string, mixed>>  $bodies
     * @return array<string, array{body: array<string, mixed>, latency_ms: int}|Throwable>
     */
    public function send(array $bodies, int $concurrency, int $timeout = 300): array
    {
        if ($bodies === []) {
            return [];
        }

        $key = $this->key();
        $url = rtrim((string) config('ai.providers.openai.url'), '/');
        $started = hrtime(true);

        /** @var array<string, Response|Throwable> $responses */
        $responses = Http::pool(function (Pool $pool) use ($bodies, $key, $url, $timeout): void {
            foreach ($bodies as $id => $body) {
                $pool->as((string) $id)->withToken($key)->baseUrl($url)->acceptJson()->timeout($timeout)->post('responses', $body);
            }
        }, max(1, $concurrency));

        $results = [];

        foreach ($bodies as $id => $body) {
            $response = $responses[$id] ?? new RuntimeException('The request was not sent.');

            if ($response instanceof Throwable) {
                $results[$id] = $response;

                continue;
            }

            if (! $response->successful()) {
                $results[$id] = new OpenAiRequestFailed((string) ($response->json('error.message') ?? "The provider answered {$response->status()}."), $response->status());

                continue;
            }

            /** @var array<string, mixed> $decoded */
            $decoded = (array) $response->json();
            $seconds = $response->transferStats?->getTransferTime();

            $results[$id] = [
                'body' => $decoded,
                // Without transfer statistics (a faked response) the time the whole lot took.
                'latency_ms' => (int) round($seconds !== null ? $seconds * 1000 : (hrtime(true) - $started) / 1_000_000),
            ];
        }

        return $results;
    }

    /**
     * The JSON text of a response's message, decoded.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    public function structured(array $body): ?array
    {
        foreach ((array) ($body['output'] ?? []) as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'message') {
                continue;
            }

            foreach ((array) ($item['content'] ?? []) as $content) {
                if (is_array($content) && ($content['type'] ?? null) === 'output_text' && is_string($content['text'] ?? null)) {
                    $decoded = json_decode($content['text'], true);

                    return is_array($decoded) ? $decoded : null;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{input: int, cached: int, written: int, output: int}
     */
    public function usage(array $body): array
    {
        return [
            'input' => (int) data_get($body, 'usage.input_tokens', 0),
            'cached' => (int) data_get($body, 'usage.input_tokens_details.cached_tokens', 0),
            'written' => (int) data_get($body, 'usage.input_tokens_details.cache_write_tokens', 0),
            'output' => (int) data_get($body, 'usage.output_tokens', 0),
        ];
    }

    public function key(): string
    {
        $key = config('ai.providers.openai.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('No OpenAI key configured.');
        }

        return $key;
    }
}
