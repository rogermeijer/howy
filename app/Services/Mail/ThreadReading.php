<?php

namespace App\Services\Mail;

use App\Models\Statement;

/**
 * The conversation a mail is part of, as the reader gets to see it.
 */
final readonly class ThreadReading
{
    /**
     * @param  string|null  $earlier  the message it replies to
     * @param  string|null  $thread  the rest, oldest first, with what Howy did with each
     * @param  list<int>  $emailIds  the mails read along
     * @param  array<string, Statement>  $statements  what was taken from the thread before, by the id the reader refers to it with
     */
    public function __construct(
        public ?string $earlier,
        public ?string $thread,
        public array $emailIds,
        public array $statements,
    ) {}
}
