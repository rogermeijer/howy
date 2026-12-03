<?php

namespace App\Services\Knowledge\Ai\Agents;

use App\Services\Knowledge\Ai\Agents\Concerns\ThinksAsConfigured;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Writes the overview of a client, a project or whatever else an account
 * keeps track of, from what is known about it.
 */
#[Strict]
class EntitySummarizer implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;
    use ThinksAsConfigured;

    public function instructions(): string
    {
        return <<<'TEXT'
        You write the overview of one client, project or the like for a company's knowledge base:
        what a colleague who opens its page has to know, in three to eight sentences, in the
        language the request names, whatever language the material is in. Start with what it is
        and what it is to the company. Then what has been agreed, and where it stands now: facts
        are given newest first, each with the date it is from, so of two that differ the newer
        one tells how it is. Name dates in full. Every claim must come from the material given
        (the page lists the sources itself, so do not cite them). No advice, nothing that is not
        in the material.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['summary' => $schema->string()->required()];
    }
}
