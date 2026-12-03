<?php

namespace App\Services\Knowledge\Ai\Replay;

use Closure;

/**
 * How much two answers to the same prompt agree, in the three ways an answer
 * can be held against another:
 *
 * - labels: choices and numbers (a verdict, an intent, a yes or no), equal or not;
 * - texts: what was written (a summary, an answer), by how close in meaning;
 * - items: what was listed without ids (facts, statements, mentions), by how
 *   many of the first answer's items the second one has too.
 *
 * Lists whose items carry an id are held against each other item by item.
 *
 * @phpstan-type Tally array{labels: int, labels_equal: int, texts: list<float>, items: int, items_found: int, items_after: int}
 */
class ReplayComparison
{
    /** Thinking out loud and self-reported certainty say nothing about the outcome. */
    private const array IGNORED = ['reasoning'];

    private const array ID_KEYS = ['id', 'section_id', 'fact_id', 'page'];

    private const array TEXT_KEYS = ['statement', 'text', 'mention', 'name', 'question', 'context', 'summary'];

    /** @var Tally */
    private array $tally = ['labels' => 0, 'labels_equal' => 0, 'texts' => [], 'items' => 0, 'items_found' => 0, 'items_after' => 0];

    /**
     * @param  Closure(list<string>): list<list<float>>  $embed
     * @param  float  $same  from this cosine similarity two listed items are the same one
     */
    public function __construct(private readonly Closure $embed, private readonly float $same = 0.8) {}

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return Tally
     */
    public function compare(array $before, array $after): array
    {
        $this->tally = ['labels' => 0, 'labels_equal' => 0, 'texts' => [], 'items' => 0, 'items_found' => 0, 'items_after' => 0];
        $this->value($before, $after);

        return $this->tally;
    }

    private function value(mixed $before, mixed $after): void
    {
        if (is_array($before) && array_is_list($before)) {
            $this->list($before, is_array($after) ? array_values($after) : []);

            return;
        }

        if (is_array($before)) {
            foreach ($before as $key => $value) {
                if (! in_array($key, self::IGNORED, true)) {
                    $this->value($value, is_array($after) ? ($after[$key] ?? null) : null);
                }
            }

            return;
        }

        if ($this->isLabel($before)) {
            $this->tally['labels']++;
            $this->tally['labels_equal'] += $this->equal($before, $after) ? 1 : 0;

            return;
        }

        $this->tally['texts'][] = is_string($after) && trim($after) !== ''
            ? $this->similarity((string) $before, $after)
            : 0.0;
    }

    /**
     * @param  list<mixed>  $before
     * @param  list<mixed>  $after
     */
    private function list(array $before, array $after): void
    {
        $objects = fn (array $items): bool => $items !== [] && array_all($items, fn (mixed $item): bool => is_array($item) && ! array_is_list($item));

        // Plain values (ids of sources, of sections): a set.
        if (! $objects($before) && ! $objects($after)) {
            $union = array_unique([...array_map(strval(...), array_filter($before, is_scalar(...))), ...array_map(strval(...), array_filter($after, is_scalar(...)))]);
            $both = array_intersect(array_map(strval(...), array_filter($before, is_scalar(...))), array_map(strval(...), array_filter($after, is_scalar(...))));
            $this->tally['labels'] += count($union);
            $this->tally['labels_equal'] += count(array_unique($both));

            return;
        }

        $id = array_find(self::ID_KEYS, fn (string $key): bool => array_all([...$before, ...$after], fn (mixed $item): bool => is_array($item) && array_key_exists($key, $item)));

        if ($id !== null) {
            $byId = [];

            foreach ($after as $item) {
                $byId[(string) $item[$id]] = $item;
            }

            foreach ($before as $item) {
                $this->value(array_diff_key($item, [$id => true]), $byId[(string) $item[$id]] ?? null);
            }

            return;
        }

        $texts = fn (array $items): array => array_values(array_filter(array_map($this->primary(...), $items), fn (string $text): bool => $text !== ''));
        [$known, $new] = [$texts($before), $texts($after)];

        $this->tally['items'] += count($known);
        $this->tally['items_after'] += count($new);

        if ($known === [] || $new === []) {
            return;
        }

        $vectors = ($this->embed)([...$known, ...$new]);
        $taken = [];

        foreach (array_keys($known) as $i) {
            $best = null;
            $score = $this->same;

            foreach (array_keys($new) as $j) {
                if (isset($taken[$j])) {
                    continue;
                }

                $cosine = $this->cosine($vectors[$i], $vectors[count($known) + $j]);

                if ($cosine >= $score) {
                    [$best, $score] = [$j, $cosine];
                }
            }

            if ($best !== null) {
                $taken[$best] = true;
                $this->tally['items_found']++;
            }
        }
    }

    /**
     * What an item says: its statement, its name, else its longest text.
     */
    private function primary(mixed $item): string
    {
        if (! is_array($item)) {
            return is_scalar($item) ? (string) $item : '';
        }

        foreach (self::TEXT_KEYS as $key) {
            if (is_string($item[$key] ?? null) && trim($item[$key]) !== '') {
                return $item[$key];
            }
        }

        $strings = array_filter($item, is_string(...));
        usort($strings, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $strings[0] ?? '';
    }

    private function isLabel(mixed $value): bool
    {
        return ! is_string($value) || (mb_strlen($value) <= 24 && ! preg_match('/\s/', trim($value)));
    }

    private function equal(mixed $before, mixed $after): bool
    {
        if ((is_int($before) || is_float($before)) && (is_int($after) || is_float($after))) {
            // A certainty of 0.8 and one of 0.9 say the same.
            return is_int($before) && is_int($after) ? $before === $after : abs($before - $after) <= 0.2;
        }

        return is_string($before) && is_string($after)
            ? mb_strtolower(trim($before)) === mb_strtolower(trim($after))
            : $before === $after;
    }

    private function similarity(string $before, string $after): float
    {
        if (trim($before) === trim($after)) {
            return 1.0;
        }

        $vectors = ($this->embed)([$before, $after]);

        return $this->cosine($vectors[0], $vectors[1]);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        foreach ($a as $index => $value) {
            $dot += $value * ($b[$index] ?? 0.0);
            $normA += $value ** 2;
            $normB += ($b[$index] ?? 0.0) ** 2;
        }

        return $normA > 0.0 && $normB > 0.0 ? $dot / (sqrt($normA) * sqrt($normB)) : 0.0;
    }
}
