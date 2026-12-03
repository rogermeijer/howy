<?php

namespace App\Services\Knowledge\Entities;

use App\Models\Entity;

/**
 * One that a text may be about, how it was found and what is known of it, for
 * the model to judge by.
 */
final class EntityCandidate
{
    /** @var list<string> identifier, thread, name, knowledge, abbreviation or similar */
    public array $matched = [];

    /** A short or shared name is never enough by itself. */
    public bool $ambiguous = false;

    public float $score = 0;

    /** @var list<string> */
    public array $facts = [];

    public function __construct(public readonly Entity $entity) {}

    public function add(string $how, float $score, bool $ambiguous = false): void
    {
        if (! in_array($how, $this->matched, true)) {
            $this->matched[] = $how;
        }

        $this->ambiguous = $this->ambiguous || $ambiguous;
        $this->score = max($this->score, $score);
    }

    /**
     * It was found by something that says who it is, not just by what looks
     * like it: the model's certainty counts.
     */
    public function isRecognised(): bool
    {
        $other = array_intersect($this->matched, ['identifier', 'thread', 'knowledge']) !== [];

        return in_array('identifier', $this->matched, true) || (in_array('name', $this->matched, true) && (! $this->ambiguous || $other));
    }
}
