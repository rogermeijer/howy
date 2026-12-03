<?php

namespace Tests\Feature\Knowledge;

use App\Services\Knowledge\Ai\PromptCache;
use GuzzleHttp\Psr7\Request;
use Tests\TestCase;

/**
 * A request to OpenAI writes to the prompt cache only where a later request
 * reads it back: after long instructions, and where a prompt is marked.
 */
class PromptCacheTest extends TestCase
{
    public function test_a_mark_becomes_a_breakpoint_and_nothing_else_is_written(): void
    {
        $body = PromptCache::apply($this->body('Kort.', 'Het document.'.PromptCache::MARK.'De fragmenten.'));

        $this->assertSame(['mode' => 'explicit'], $body['prompt_cache_options']);
        $this->assertSame('Kort.', $body['input'][0]['content']);
        $this->assertSame([
            ['type' => 'input_text', 'text' => 'Het document.', 'prompt_cache_breakpoint' => ['mode' => 'explicit']],
            ['type' => 'input_text', 'text' => 'De fragmenten.'],
        ], $body['input'][1]['content']);
    }

    public function test_an_unmarked_request_is_still_sent_in_explicit_mode(): void
    {
        $body = PromptCache::apply($this->body('Kort.', 'Een vraag.'));

        // Left alone, the provider writes every request to its cache, at a price.
        $this->assertSame(['mode' => 'explicit'], $body['prompt_cache_options']);
        $this->assertSame([['type' => 'input_text', 'text' => 'Een vraag.']], $body['input'][1]['content']);
    }

    public function test_long_instructions_are_cached_and_short_ones_are_not(): void
    {
        $long = str_repeat('Instructions that are the same for every call. ', 120);
        $body = PromptCache::apply($this->body($long, 'Een vraag.'));

        $this->assertSame([['type' => 'input_text', 'text' => $long, 'prompt_cache_breakpoint' => ['mode' => 'explicit']]], $body['input'][0]['content']);

        $this->assertSame('Kort.', PromptCache::apply($this->body('Kort.', 'Een vraag.'))['input'][0]['content']);
    }

    public function test_no_more_than_four_breakpoints(): void
    {
        $long = str_repeat('Instructions that are the same for every call. ', 120);
        $prompt = implode(PromptCache::MARK, ['a', 'b', 'c', 'd', 'e', 'f']);

        $body = PromptCache::apply($this->body($long, $prompt));
        $breakpoints = count(array_filter([...$body['input'][0]['content'], ...$body['input'][1]['content']], fn (array $block): bool => isset($block['prompt_cache_breakpoint'])));

        $this->assertSame(4, $breakpoints);
        $this->assertSame('abcdef', implode('', array_column($body['input'][1]['content'], 'text')));
    }

    public function test_a_model_that_does_not_know_breakpoints_gets_the_text_alone(): void
    {
        $body = PromptCache::apply($this->body('Kort.', 'Het document.'.PromptCache::MARK.'De fragmenten.', 'gpt-5.4-mini'));

        $this->assertArrayNotHasKey('prompt_cache_options', $body);
        $this->assertSame([['type' => 'input_text', 'text' => 'Het document.De fragmenten.']], $body['input'][1]['content']);
    }

    public function test_it_can_be_turned_off(): void
    {
        config(['knowledge.llm.prompt_cache.explicit' => false]);

        $this->assertArrayNotHasKey('prompt_cache_options', PromptCache::apply($this->body('Kort.', 'Een vraag.')));
    }

    public function test_requests_of_the_ai_package_are_rewritten_on_their_way_out(): void
    {
        config(['ai.providers.openai.url' => 'https://api.openai.com/v1']);

        $json = (string) json_encode($this->body('Kort.', 'Het document.'.PromptCache::MARK.'De fragmenten.'));
        $sent = PromptCache::middleware(new Request('POST', 'https://api.openai.com/v1/responses', ['Content-Type' => 'application/json'], $json));
        $body = json_decode((string) $sent->getBody(), true);

        $this->assertSame(['mode' => 'explicit'], $body['prompt_cache_options']);
        $this->assertSame('Het document.', $body['input'][1]['content'][0]['text']);
        $this->assertSame((string) strlen((string) $sent->getBody()), $sent->getHeaderLine('Content-Length'));

        // Embeddings, files and other hosts are left as they are.
        $other = new Request('POST', 'https://api.openai.com/v1/embeddings', [], $json);
        $this->assertSame($other, PromptCache::middleware($other));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $instructions, string $prompt, string $model = 'gpt-6-luna'): array
    {
        return [
            'model' => $model,
            'input' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $prompt]]],
            ],
        ];
    }
}
