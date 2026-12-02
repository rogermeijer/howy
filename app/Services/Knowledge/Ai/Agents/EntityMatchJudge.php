<?php

namespace App\Services\Knowledge\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Judges whether something in which a name stands is really about the client
 * or project of that name.
 */
#[Strict]
class EntityMatchJudge implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return <<<'TEXT'
        A company keeps track of which client, project and so on its knowledge is about. You get
        <entities>, each with an id such as "K1", its kind, other names, a description and a few
        things known of it; and <items> from the knowledge base, each with an id such as "N1", in
        which the name of one of them (entity) stands. Say for every item how sure you are that
        it is about that one:
        - confidence: 0 to 1. 1 when it says something of that very client or project. Low when
          the name means something else there (an ordinary word, another organisation or place),
          or when it only names it in passing and tells nothing of it.
        - reason: one short sentence in the language the request names, for the person who may
          have to decide. Never mention ids.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->items(
                $schema->object([
                    'id' => $schema->string()->required(),
                    'confidence' => $schema->number()->required(),
                    'reason' => $schema->string()->required(),
                ])->withoutAdditionalProperties()
            )->required(),
        ];
    }
}
