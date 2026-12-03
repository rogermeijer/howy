<?php

namespace App\Enums;

/**
 * What a run does.
 */
enum RunKind: string
{
    /** Reads what came in and decides what has to happen with it. */
    case Read = 'read';

    /** Looks something up in the knowledge base and words an answer. */
    case Answer = 'answer';

    /** Adds to the knowledge base: statements, or a document. */
    case Learn = 'learn';

    /** Finds what is known already about a client, a project and so on. */
    case Link = 'link';

    /** Says what knowledge is about after all, held against where it goes. */
    case Correct = 'correct';

    public function label(): string
    {
        return match ($this) {
            self::Read => __('Reading'),
            self::Answer => __('Answering'),
            self::Learn => __('Learning'),
            self::Link => __('Finding existing knowledge'),
            self::Correct => __('Correcting what it is about'),
        };
    }
}
