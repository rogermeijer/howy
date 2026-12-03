<?php

namespace Tests\Feature\Knowledge;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Services\Knowledge\Ai\Agents\DocumentSummarizer;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRequest;
use App\Services\Knowledge\Ai\OpenAiRequestFailed;
use App\Services\Knowledge\Ai\PromptCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;
use Throwable;

/**
 * Calls of one step that do not need each other's answer go to the provider
 * together. Each comes back under its own id, is logged like any other call,
 * and fails on its own.
 */
class AiGatewayManyTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeKnowledgeAi();
        config(['knowledge.llm.concurrency' => 3, 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Http::preventStrayRequests();
        Sleep::fake();

        $this->account = Account::factory()->create();
    }

    public function test_requests_go_out_together_and_come_back_under_their_id(): void
    {
        Http::fake(['api.openai.com/v1/responses' => fn (Request $request) => Http::response($this->answer(
            'Samenvatting van '.$this->promptOf($request).'.',
            ['input_tokens' => 2000, 'output_tokens' => 50, 'input_tokens_details' => ['cached_tokens' => 1200, 'cache_write_tokens' => 300]],
        ))]);

        Tenancy::for($this->account, function (): void {
            $results = app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'A', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'B', 'summary'),
                new BatchRequest('c', new DocumentSummarizer, 'C', 'summary'),
            ]);

            $this->assertSame(['a', 'b', 'c'], array_keys($results));
            $this->assertSame(['summary' => 'Samenvatting van B.'], $results['b']);

            $records = AiUsageRecord::query()->with('payload')->orderBy('id')->get();

            $this->assertCount(3, $records);
            $this->assertSame(['summary'], $records->pluck('step')->unique()->all());
            $this->assertSame('DocumentSummarizer', $records[0]->agent);
            $this->assertSame(1200, $records[0]->cached_input_tokens);
            $this->assertSame(300, $records[0]->cache_write_input_tokens);
            $this->assertSame('A', $records[0]->payload?->input);
            $this->assertStringContainsString('Samenvatting van A.', (string) $records[0]->payload?->output);

            // 500 plain, 1200 read and 300 written (1.25 times plain) input tokens, 50 output.
            $this->assertSame(
                (int) round(500 * 0.10 + 1200 * 0.01 + 300 * 0.125 + 50 * 0.50),
                $records[0]->estimated_cost_micros,
            );
        });

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request['input'][0]['role'] === 'system'
            && $request['text']['format']['type'] === 'json_schema'
            && $request['reasoning'] === ['effort' => 'low']
            && $request['store'] === false);
    }

    public function test_one_that_fails_does_not_cost_the_others_theirs(): void
    {
        Http::fake(['api.openai.com/v1/responses' => fn (Request $request) => $this->promptOf($request) === 'B'
            ? Http::response(['error' => ['message' => 'The schema is not valid.']], 400)
            : Http::response($this->answer('Goed.'))]);

        Tenancy::for($this->account, function (): void {
            $results = app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'A', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'B', 'summary'),
            ]);

            $this->assertSame(['summary' => 'Goed.'], $results['a']);
            $this->assertInstanceOf(OpenAiRequestFailed::class, $results['b']);
            $this->assertSame('The schema is not valid.', $results['b']->getMessage());

            $failed = AiUsageRecord::query()->where('status', AiUsageRecord::FAILED)->sole();
            $this->assertSame('The schema is not valid.', $failed->error);
        });

        // Not asked again: it would fail the same way.
        Http::assertSentCount(2);
    }

    public function test_too_many_at_once_is_asked_once_more(): void
    {
        $turnedDown = false;

        Http::fake(['api.openai.com/v1/responses' => function (Request $request) use (&$turnedDown) {
            if ($this->promptOf($request) === 'B' && ! $turnedDown) {
                $turnedDown = true;

                return Http::response(['error' => ['message' => 'Rate limit reached.']], 429);
            }

            return Http::response($this->answer('Goed.'));
        }]);

        Tenancy::for($this->account, function (): void {
            $results = app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'A', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'B', 'summary'),
            ]);

            $this->assertSame(['summary' => 'Goed.'], $results['b']);
            $this->assertSame(2, AiUsageRecord::query()->where('status', AiUsageRecord::SUCCEEDED)->count());
        });

        Http::assertSentCount(3);
        Sleep::assertSleptTimes(1);
    }

    public function test_a_shared_start_is_written_to_the_cache_by_the_first_alone(): void
    {
        $seen = [];

        Http::fake(['api.openai.com/v1/responses' => function (Request $request) use (&$seen) {
            $seen[] = $request['input'][1]['content'];

            return Http::response($this->answer('Goed.'));
        }]);

        Tenancy::for($this->account, function (): void {
            app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'Het document.'.PromptCache::MARK.'Deel A', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'Het document.'.PromptCache::MARK.'Deel B', 'summary'),
                new BatchRequest('c', new DocumentSummarizer, 'Het document.'.PromptCache::MARK.'Deel C', 'summary'),
            ], sharedStart: true);

            // Kept as it was written: the mark is ours alone.
            $this->assertSame('Het document.Deel A', AiUsageRecord::query()->with('payload')->orderBy('id')->firstOrFail()->payload?->input);
        });

        $this->assertCount(3, $seen);
        $this->assertSame('Deel A', $seen[0][1]['text']);

        foreach ($seen as $content) {
            $this->assertSame(['type' => 'input_text', 'text' => 'Het document.', 'prompt_cache_breakpoint' => ['mode' => 'explicit']], $content[0]);
        }

        Http::assertSent(fn (Request $request): bool => $request['prompt_cache_options'] === ['mode' => 'explicit']);
    }

    public function test_one_at_a_time_they_go_through_the_agent_itself(): void
    {
        config(['knowledge.llm.concurrency' => 1]);

        Tenancy::for($this->account, function (): void {
            $results = app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'A', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'B', 'summary'),
            ]);

            $this->assertSame(['summary' => 'Samenvatting van het document.'], $results['a']);
            $this->assertSame(2, AiUsageRecord::query()->count());
        });

        Http::assertNothingSent();
    }

    public function test_a_step_at_another_provider_goes_one_at_a_time(): void
    {
        config(['knowledge.llm.providers.summary' => 'ollama', 'knowledge.llm.models.summary' => 'gemma3']);

        Tenancy::for($this->account, function (): void {
            $results = app(AiGateway::class)->structuredMany([
                new BatchRequest('a', new DocumentSummarizer, 'A'.PromptCache::MARK.'B', 'summary'),
                new BatchRequest('b', new DocumentSummarizer, 'B', 'summary'),
            ]);

            $this->assertNotInstanceOf(Throwable::class, $results['a']);

            $record = AiUsageRecord::query()->with('payload')->orderBy('id')->firstOrFail();
            $this->assertSame('ollama', $record->provider);
            $this->assertSame('gemma3', $record->model);
            $this->assertSame('AB', $record->payload?->input);
        });

        Http::assertNothingSent();
    }

    public function test_a_provider_on_our_own_machines_needs_no_key(): void
    {
        config(['ai.providers.openai.key' => null]);
        $this->assertFalse(app(AiGateway::class)->enabled());

        config(['knowledge.llm.provider' => 'ollama']);
        $this->assertTrue(app(AiGateway::class)->enabled());
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array<string, mixed>
     */
    private function answer(string $summary, array $usage = ['input_tokens' => 100, 'output_tokens' => 10]): array
    {
        return [
            'status' => 'completed',
            'model' => 'gpt-6-luna-2026-08-01',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['summary' => $summary])]]],
            ],
            'usage' => $usage,
        ];
    }

    private function promptOf(Request $request): string
    {
        return (string) $request['input'][1]['content'][0]['text'];
    }
}
