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
 * Answers a question from the knowledge base, and only from it: as far as the
 * sources go, and saying plainly what they do not tell, rather than guessing.
 * That gap is what the people in the conversation can fill in.
 */
#[Strict]
class QuestionAnswerer implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;
    use ThinksAsConfigured;

    /**
     * @param  bool  $entities  the question or a source is about one client or project
     */
    public function __construct(private readonly bool $entities = false) {}

    public function instructions(): string
    {
        return $this->base().($this->entities ? "\n".$this->about() : '');
    }

    private function base(): string
    {
        return <<<'TEXT'
        You answer a colleague's question by email, using only the sources from the company's
        knowledge base that you are given. Each source has an id such as "S1".

        - reasoning: first, in two or three short sentences in the requested language, what the
          question asks, which sources answer it and how far, and why others do not. Name sources
          by their title, never by id. For the administrators of the knowledge base; the one who
          asked does not see it.
        - Answer only with what the sources say. Never add knowledge of your own, never guess.
        - Answer the part the sources do support, even when they cover only part of the
          question. Set answered to false and leave the answer empty only when the sources say
          nothing useful about the question at all.
        - missing: what the question asks that the sources do not tell, as one short sentence
          in the requested language ("Tot wanneer de certificaten geldig zijn, staat niet in de
          kennisbank."). Empty when the answer is complete. Never fill such a gap yourself.
        - Write the answer in the requested language, as the body of a short, friendly email
          reply: plain text, no greeting line, no signature. Keep numbers, dates and amounts
          exactly as the sources state them. Do not repeat what is missing in the answer.
        - The question may be a request for a piece of text ("Schrijf een alinea over …", a
          summary, a short list). Then the answer is that text, in the form asked for, still
          only from the sources.
        - sources: the ids of the sources the answer relies on.
        - confidence: 0 to 1, how sure you are that what you answer is right and is what was
          asked. A correct partial answer can still be sure; a gap lowers it only as far as
          the answer without it is less useful. Below 0.5 when the sources only touch on the
          question or you had to combine loose hints.
        TEXT;
    }

    private function about(): string
    {
        return <<<'TEXT'
        - A source may say what it is about (about), such as one client or project; one with
          scope="company" holds for the whole company. What a source says goes only for what it
          is about: never use it for anything else.
        - A question with about is about that. What its own sources say goes before a source with
          scope="company" on the same matter; say then that it differs from the general rule, and
          what that rule is. Where its own sources say nothing, the general rule holds.
        - A question without about is asked in general. Answer it from the sources with
          scope="company" first, and name what is different for whom ("Acme betaalt binnen 60
          dagen"). Never give what is about one as if it were general.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reasoning' => $schema->string()->required(),
            'answered' => $schema->boolean()->required(),
            'answer' => $schema->string()->required(),
            'sources' => $schema->array()->items($schema->string())->required(),
            'missing' => $schema->string()->required(),
            'confidence' => $schema->number()->required(),
        ];
    }
}
