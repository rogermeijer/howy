<?php

namespace App\Services\Knowledge\Ai;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * Where a prompt may be cached by the provider, and nowhere else.
 *
 * From GPT-5.6 on, OpenAI caches a prompt up to a breakpoint, and left alone it
 * puts one at the very end of every request: a write (1.25 times the input
 * price) of a prompt no later request repeats, and nothing read back, because
 * a shared start inside one message is not a boundary. So every request is
 * sent in explicit mode, which writes nothing on its own, with a breakpoint
 * only where the same text really comes back:
 *
 * - after the instructions, when they are long enough to be cached at all;
 * - wherever a prompt carries PromptCache::MARK, e.g. after the document that
 *   every context-line request of a version starts with.
 *
 * A first request writes the cache, so requests that share a start are not sent
 * all at once: see AiGateway::structuredMany().
 */
class PromptCache
{
    /**
     * Put in a prompt after the part that later prompts repeat. A private-use
     * character: it never stands in a text, and never reaches a model.
     */
    public const string MARK = "\u{E000}";

    /** OpenAI caches nothing shorter, and takes four writes a request. */
    private const int MIN_TOKENS = 1024;

    private const int MAX_BREAKPOINTS = 4;

    public static function strip(string $text): string
    {
        return str_replace(self::MARK, '', $text);
    }

    /**
     * Whether the model takes explicit breakpoints.
     */
    public static function explicit(string $model): bool
    {
        return (bool) config('knowledge.llm.prompt_cache.explicit')
            && preg_match((string) config('knowledge.llm.prompt_cache.models'), $model) === 1;
    }

    /**
     * A Responses API request, with its marks turned into breakpoints, or just
     * taken out for a model that does not know them.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function apply(array $body): array
    {
        if (! is_array($body['input'] ?? null)) {
            return $body;
        }

        $explicit = self::explicit((string) ($body['model'] ?? ''));
        $left = self::MAX_BREAKPOINTS;
        $first = true;

        foreach ($body['input'] as $index => $message) {
            if (! is_array($message) || ! in_array($message['role'] ?? null, ['system', 'developer', 'user'], true)) {
                continue;
            }

            $instructions = $first && $message['role'] !== 'user';
            $first = false;
            $content = $message['content'] ?? null;

            if (is_string($content)) {
                // Long instructions are the same for every call of an agent.
                $marked = $instructions && ! str_contains($content, self::MARK) && self::tokens($content) >= self::MIN_TOKENS
                    ? $content.self::MARK
                    : $content;

                if (! str_contains($marked, self::MARK)) {
                    continue;
                }

                $body['input'][$index]['content'] = $explicit ? self::blocks($marked, $left) : self::strip($marked);

                continue;
            }

            if (! is_array($content)) {
                continue;
            }

            $blocks = [];

            foreach ($content as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'input_text' || ! str_contains((string) ($block['text'] ?? ''), self::MARK)) {
                    $blocks[] = $block;

                    continue;
                }

                $blocks = [...$blocks, ...($explicit ? self::blocks((string) $block['text'], $left) : [['type' => 'input_text', 'text' => self::strip((string) $block['text'])]])];
            }

            $body['input'][$index]['content'] = $blocks;
        }

        if ($explicit) {
            $body['prompt_cache_options'] = ['mode' => 'explicit', ...(array) ($body['prompt_cache_options'] ?? [])];
        }

        return $body;
    }

    /**
     * For the HTTP client: requests the laravel/ai package builds get the same
     * treatment as the ones built here.
     */
    public static function middleware(RequestInterface $request): RequestInterface
    {
        $base = rtrim((string) config('ai.providers.openai.url'), '/');

        if ($request->getMethod() !== 'POST' || (string) $request->getUri() !== $base.'/responses') {
            return $request;
        }

        $body = json_decode((string) $request->getBody(), true);

        if (! is_array($body)) {
            return $request;
        }

        $applied = self::apply($body);

        if ($applied === $body) {
            return $request;
        }

        $json = (string) json_encode($applied, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $request->withBody(Utils::streamFor($json))->withHeader('Content-Length', (string) strlen($json));
    }

    /**
     * A marked text as content blocks: each part before a mark ends in a
     * breakpoint, while there are breakpoints left.
     *
     * @return list<array<string, mixed>>
     */
    private static function blocks(string $text, int &$left): array
    {
        $parts = explode(self::MARK, $text);
        $last = array_key_last($parts);
        $blocks = [];
        $pending = '';

        foreach ($parts as $index => $part) {
            $pending .= $part;

            if ($index === $last) {
                break;
            }

            // No write left: it joins what follows.
            if ($left < 1 || $pending === '') {
                continue;
            }

            $blocks[] = ['type' => 'input_text', 'text' => $pending, 'prompt_cache_breakpoint' => ['mode' => 'explicit']];
            $pending = '';
            $left--;
        }

        if ($pending !== '') {
            $blocks[] = ['type' => 'input_text', 'text' => $pending];
        }

        return $blocks;
    }

    /**
     * A cautious count: English prose runs near four characters a token, and
     * a breakpoint under the minimum would only spend one of the four writes.
     */
    private static function tokens(string $text): int
    {
        return (int) floor(mb_strlen($text) / 4);
    }
}
