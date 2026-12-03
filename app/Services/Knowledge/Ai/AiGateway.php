<?php

namespace App\Services\Knowledge\Ai;

use App\Models\AiCallPayload;
use App\Models\AiUsageRecord;
use App\Models\Email;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Runs\CurrentRun;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

/**
 * The one way out to an AI provider. Every call goes through here, so this is
 * where we decide what may leave the application and where every token is
 * accounted to the account and the step that spent it.
 *
 * What is sent: document text (chunks, sections, whole documents for context
 * lines), for scanned pages the pages themselves, and for mail addressed to a
 * mailbox its subject and new text, and earlier mails of its thread as context
 * (with their senders' names), with any addresses in it masked, and with both what the
 * knowledge base is about (KnowledgeProfile), and, while the account keeps
 * track of them, the names, descriptions and a few facts of the clients and
 * projects a text may be about. Never their domains, addresses or codes, the
 * envelope (senders, recipients), account or user names, email addresses or ids. With OPENAI_STORE=false OpenAI keeps no copy
 * for later retrieval; OpenAI does not train on API data.
 *
 * What is kept here: every call, failed ones included, as an AiUsageRecord
 * (tokens, cost, latency, agent, thread) for good, and what was sent and
 * received as an encrypted AiCallPayload, pruned after
 * knowledge.ai_log.payload_retention_days. Super-admins read them at /admin/ai.
 */
class AiGateway
{
    /** Calls made to hold an outcome against an earlier one are kept apart from the work. */
    private bool $replaying = false;

    public function __construct(private readonly OpenAiResponses $openAi) {}

    /**
     * Make calls that are not work: a kept call run again to compare. They
     * are recorded under "replay:" and the step they replay.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function replaying(Closure $work): mixed
    {
        $before = $this->replaying;
        $this->replaying = true;

        try {
            return $work();
        } finally {
            $this->replaying = $before;
        }
    }

    /**
     * Whether there is a provider to call. One that runs on our own machines
     * (Ollama) needs no key.
     */
    public function enabled(): bool
    {
        $provider = $this->provider();

        return filled(config("ai.providers.{$provider}.key"))
            || in_array($provider, (array) config('knowledge.llm.keyless_providers'), true);
    }

    /**
     * Embed texts, in input order.
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts, string $step, ?Model $subject = null): array
    {
        $this->ensureEnabled();

        if ($texts === []) {
            return [];
        }

        $provider = (string) config('knowledge.embeddings.provider');
        $model = (string) config('knowledge.embeddings.model');
        $vectors = [];

        // OpenAI takes up to 2048 inputs a request; stay well below the token cap too.
        foreach (array_chunk($texts, 64) as $batch) {
            $started = hrtime(true);

            try {
                $response = Embeddings::for($batch)
                    ->dimensions((int) config('knowledge.embeddings.dimensions'))
                    ->timeout(120)
                    ->generate($provider, $model);
            } catch (Throwable $e) {
                $this->record($step, $subject, $provider, $model, 0, 0, 0, details: new AiCallDetails(
                    agent: 'embeddings',
                    failed: true,
                    error: $e->getMessage(),
                    latencyMs: $this->since($started),
                    inputCount: count($batch),
                    input: $this->json($batch),
                ));

                throw $e;
            }

            $this->record($step, $subject, $provider, $model, $response->usage->inputTokens, 0, 0, details: new AiCallDetails(
                agent: 'embeddings',
                latencyMs: $this->since($started),
                inputCount: count($batch),
                input: $this->json($batch),
            ));

            foreach ($response->embeddings as $vector) {
                $vectors[] = array_values(array_map(floatval(...), $vector));
            }
        }

        return $vectors;
    }

    /**
     * Run an agent and return its structured result.
     *
     * @param  list<File>  $attachments
     * @return array<string, mixed>
     */
    public function structured(Agent $agent, string $prompt, string $step, ?Model $subject = null, array $attachments = []): array
    {
        $response = $this->prompt($agent, $prompt, $step, $subject, $attachments);

        if (! $response instanceof StructuredAgentResponse) {
            throw new RuntimeException('The agent did not return structured output.');
        }

        /** @var array<string, mixed> $structured */
        $structured = $response->structured;

        return $structured;
    }

    /**
     * @param  list<File>  $attachments
     */
    public function prompt(Agent $agent, string $prompt, string $step, ?Model $subject = null, array $attachments = []): AgentResponse
    {
        $this->ensureEnabled();

        $provider = $this->provider($step);
        $model = $this->modelFor($step);

        // Cache marks become breakpoints on their way to OpenAI (PromptCache);
        // nobody else knows them, and what is kept is the text itself.
        $sent = $provider === 'openai' ? $prompt : PromptCache::strip($prompt);
        $prompt = PromptCache::strip($prompt);

        for ($attempt = 1; ; $attempt++) {
            $started = hrtime(true);

            try {
                /** @var AgentResponse $response */
                $response = $agent->prompt($sent, $attachments, $provider, $model, timeout: $this->timeout($attachments !== []));

                break;
            } catch (Throwable $e) {
                $this->record($step, $subject, $provider, $model, 0, 0, 0, details: new AiCallDetails(
                    agent: class_basename($agent),
                    failed: true,
                    error: $e->getMessage(),
                    latencyMs: $this->since($started),
                    instructions: (string) $agent->instructions(),
                    input: $prompt,
                    attachments: $this->describe($attachments),
                ));

                // A connection that never answered: asked once more here, before
                // the job starts over and pays for what it had done already.
                if ($attempt > 1 || ! $e instanceof ProviderConnectionException) {
                    throw $e;
                }

                Sleep::for(2)->seconds();
            }
        }

        $usage = $response->usage;
        $this->record(
            $step,
            $subject,
            $provider,
            $model,
            $usage->inputTokens,
            (int) $usage->cacheReadInputTokens,
            $usage->outputTokens,
            written: (int) $usage->cacheWriteInputTokens,
            details: new AiCallDetails(
                agent: class_basename($agent),
                latencyMs: $this->since($started),
                instructions: (string) $agent->instructions(),
                input: $prompt,
                output: $response instanceof StructuredAgentResponse ? $this->json($response->structured) : $response->text,
                attachments: $this->describe($attachments),
            ),
        );

        return $response;
    }

    /**
     * Run several agents and return each one's structured result, or what went
     * wrong with it, by the request's id. Requests that do not need each
     * other's answer go out together, as many at a time as
     * knowledge.llm.concurrency says; with 1, or a provider we cannot reach
     * that way, they go one after another as structured() would send them.
     *
     * @param  list<BatchRequest>  $requests
     * @param  bool  $sharedStart  the prompts start the same up to a PromptCache::MARK:
     *                             the first is sent alone, so the others read what it wrote
     * @return array<string, array<string, mixed>|Throwable>
     */
    public function structuredMany(array $requests, ?Model $subject = null, bool $sharedStart = false): array
    {
        $concurrency = max(1, (int) config('knowledge.llm.concurrency'));
        $together = $concurrency > 1 && count($requests) > 1
            && array_all($requests, fn (BatchRequest $request): bool => $this->provider($request->step) === 'openai');

        if (! $together) {
            $results = [];

            foreach ($requests as $request) {
                try {
                    $results[$request->customId] = $this->structured($request->agent, $request->prompt, $request->step, $request->subject ?? $subject);
                } catch (Throwable $e) {
                    $results[$request->customId] = $e;
                }
            }

            return $results;
        }

        $this->ensureEnabled();

        $first = $sharedStart ? $this->send([$requests[0]], $subject, 1) : [];
        $rest = $this->send($sharedStart ? array_slice($requests, 1) : $requests, $subject, $concurrency);

        $results = [];

        // In the order asked, whatever order they came back in.
        foreach ($requests as $request) {
            $results[$request->customId] = $first[$request->customId] ?? $rest[$request->customId];
        }

        return $results;
    }

    /**
     * How long one call may take. A page read as an image takes its time; any
     * other that takes this long is not coming.
     */
    private function timeout(bool $reads = false): int
    {
        return $reads ? 300 : max(1, (int) config('knowledge.llm.timeout_seconds'));
    }

    /**
     * @param  list<BatchRequest>  $requests
     * @return array<string, array<string, mixed>|Throwable>
     */
    private function send(array $requests, ?Model $subject, int $concurrency): array
    {
        $byId = [];
        $bodies = [];

        foreach ($requests as $request) {
            $byId[$request->customId] = $request;
            $bodies[$request->customId] = $this->openAi->body($request->agent, $request->prompt, $this->modelFor($request->step));
        }

        $responses = $this->openAi->send($bodies, $concurrency, $this->timeout());

        // Too many at once, or a fault on their side: once more, one at a time.
        $again = array_filter($responses, fn (array|Throwable $response): bool => $response instanceof ConnectionException
            || ($response instanceof OpenAiRequestFailed && $response->passes()));

        if ($again !== []) {
            Sleep::for(2)->seconds();
            $responses = array_replace($responses, $this->openAi->send(array_intersect_key($bodies, $again), 1, $this->timeout()));
        }

        $results = [];

        foreach ($byId as $id => $request) {
            $response = $responses[$id];
            $model = $this->modelFor($request->step);
            $structured = $response instanceof Throwable ? null : $this->openAi->structured($response['body']);

            if ($response instanceof Throwable || $structured === null) {
                $error = $response instanceof Throwable ? $response : new RuntimeException('The agent did not return structured output.');

                $this->record($request->step, $request->subject ?? $subject, 'openai', $model, 0, 0, 0, details: new AiCallDetails(
                    agent: class_basename($request->agent),
                    failed: true,
                    error: $error->getMessage(),
                    latencyMs: $response instanceof Throwable ? null : $response['latency_ms'],
                    instructions: (string) $request->agent->instructions(),
                    input: PromptCache::strip($request->prompt),
                ));

                $results[$id] = $error;

                continue;
            }

            $usage = $this->openAi->usage($response['body']);

            $this->record($request->step, $request->subject ?? $subject, 'openai', $model, $usage['input'], $usage['cached'], $usage['output'], written: $usage['written'], details: new AiCallDetails(
                agent: class_basename($request->agent),
                latencyMs: $response['latency_ms'],
                instructions: (string) $request->agent->instructions(),
                input: PromptCache::strip($request->prompt),
                output: $this->json($structured),
            ));

            $results[$id] = $structured;
        }

        return $results;
    }

    /**
     * Record a call, or usage of work done elsewhere, e.g. a batch whose
     * results came in.
     */
    public function record(
        string $step,
        ?Model $subject,
        string $provider,
        string $model,
        int $input,
        int $cached,
        int $output,
        bool $batch = false,
        ?AiCallDetails $details = null,
        int $written = 0,
    ): AiUsageRecord {
        $record = AiUsageRecord::create([
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'thread_key' => $subject instanceof Email ? $subject->provider_thread_id : null,
            'run_id' => app(CurrentRun::class)->id(),
            'step' => $this->replaying ? Str::limit('replay:'.$step, 40, '') : $step,
            'agent' => $details?->agent,
            'provider' => $provider,
            'model' => $model,
            'status' => $details?->failed ? AiUsageRecord::FAILED : AiUsageRecord::SUCCEEDED,
            'error' => $details?->error === null ? null : Str::limit($details->error, 2000),
            'latency_ms' => $details?->latencyMs,
            'input_count' => $details?->inputCount,
            'input_tokens' => $input,
            'cached_input_tokens' => $cached,
            'cache_write_input_tokens' => $written,
            'output_tokens' => $output,
            'is_batch' => $batch,
            'estimated_cost_micros' => $this->costMicros($model, $input, $cached, $output, $batch, $written),
        ]);

        if ($details !== null && $details->hasPayload() && config('knowledge.ai_log.payloads')) {
            AiCallPayload::create([
                'ai_usage_record_id' => $record->id,
                'instructions' => $details->instructions,
                'input' => $details->input,
                'output' => $details->output,
                'attachments' => $details->attachments === [] ? null : $details->attachments,
            ]);
        }

        return $record;
    }

    public function modelFor(string $step): string
    {
        return (string) config("knowledge.llm.models.{$step}", config('ai.providers.'.$this->provider($step).'.models.text.default'));
    }

    /**
     * The provider a step goes to: its own when one is set for it, else the
     * one everything goes to.
     */
    public function provider(?string $step = null): string
    {
        $own = $step === null ? null : config("knowledge.llm.providers.{$step}");

        return is_string($own) && $own !== '' ? $own : (string) config('knowledge.llm.provider');
    }

    /**
     * Estimated cost in millionths of a dollar. Prices are per million tokens,
     * so a token costs exactly its price in micro-dollars. Input is billed as
     * read from the cache, written to it, or neither; never twice.
     */
    public function costMicros(string $model, int $input, int $cached, int $output, bool $batch = false, int $written = 0): int
    {
        $price = $this->priceFor($model);

        if ($price === null) {
            return 0;
        }

        $cost = max(0, $input - $cached - $written) * $price['input']
            + $cached * $price['cached_input']
            + $written * ($price['cache_write'] ?? $price['input'] * 1.25)
            + $output * $price['output'];

        return (int) round($batch ? $cost / 2 : $cost);
    }

    /**
     * The configured price for a model. Providers report dated snapshots
     * (gpt-6-luna-2026-08-01) where we configure the alias, so the longest
     * configured name the model starts with counts too.
     *
     * @return array{input: float, cached_input: float, output: float, cache_write?: float}|null
     */
    private function priceFor(string $model): ?array
    {
        /** @var array<string, array{input: float, cached_input: float, output: float, cache_write?: float}> $pricing */
        $pricing = (array) config('knowledge.pricing', []);

        if (isset($pricing[$model])) {
            return $pricing[$model];
        }

        $match = collect(array_keys($pricing))
            ->filter(fn (string $name): bool => str_starts_with($model, $name.'-'))
            ->sortByDesc(fn (string $name): int => strlen($name))
            ->first();

        return $match === null ? null : $pricing[$match];
    }

    private function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param  list<File>  $attachments
     * @return list<array{type: string, name: string|null, mime_type: string|null}>
     */
    private function describe(array $attachments): array
    {
        return array_map(fn (File $file): array => [
            'type' => class_basename($file),
            'name' => $file->name(),
            'mime_type' => $file->mimeType(),
        ], $attachments);
    }

    private function ensureEnabled(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('No AI provider is configured (OPENAI_API_KEY).');
        }
    }
}
