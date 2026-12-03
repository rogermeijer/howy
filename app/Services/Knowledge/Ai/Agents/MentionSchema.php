<?php

namespace App\Services\Knowledge\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;

/**
 * A name in a text and what it is, the same whether a mail or a document is
 * read (MentionReading). Only a document has roles in place of names.
 */
class MentionSchema
{
    public static function item(JsonSchema $schema, bool $roles = false): ObjectType
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'text' => $schema->string()->required(),
            ...($roles ? ['role' => $schema->boolean()->required()] : []),
            'sentence' => $schema->string()->required(),
            'type' => $schema->string()->required(),
            'is' => $schema->string()->enum(['existing', 'new', 'own', 'outside', 'unknown'])->required(),
            'entity' => $schema->string()->required(),
            'certain' => $schema->boolean()->required(),
            'alternatives' => $schema->array()->items($schema->string())->required(),
            'new_name' => $schema->string()->required(),
            'aliases' => $schema->array()->items($schema->string())->required(),
            'reason' => $schema->string()->required(),
        ])->withoutAdditionalProperties();
    }
}
