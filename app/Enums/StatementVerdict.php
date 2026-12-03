<?php

namespace App\Enums;

/**
 * How a statement compares with what the knowledge base knows.
 */
enum StatementVerdict: string
{
    case New = 'new';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
    /** About an entity, and different from what holds for the whole organisation: both hold. */
    case Exception = 'exception';

    /**
     * It is something the knowledge base did not have, beside what it has.
     */
    public function adds(): bool
    {
        return in_array($this, self::adding(), true);
    }

    /**
     * @return list<self>
     */
    public static function adding(): array
    {
        return [self::New, self::Exception];
    }
}
