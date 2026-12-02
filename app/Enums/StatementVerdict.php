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
}
