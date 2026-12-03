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
 * Compares statements from a mail or a document with the facts the knowledge
 * base already holds: new, already known, or in contradiction with a fact,
 * and then which of the two most likely holds.
 */
#[Strict]
class FactConflictChecker implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;
    use ThinksAsConfigured;

    /**
     * @param  bool  $entities  some of it is about one client or project: that differs, it does not contradict
     */
    public function __construct(private readonly bool $entities = false) {}

    public function instructions(): string
    {
        return $this->base().($this->entities ? "\n\n".$this->about() : '');
    }

    private function base(): string
    {
        return <<<'TEXT'
        You check new statements against the facts a company's knowledge base already holds.

        You get statements, each with an id such as "N1", and under each the existing facts
        most like it, each with a numeric id. Both say where they come from (source) and, where
        known, when that was written (dated) and from when it holds (valid_from). For every
        statement decide:
        - "duplicate": an existing fact already says the same thing (wording may differ).
        - "contradicts": an existing fact says something incompatible about the same matter
          (another amount, date, rule or outcome). A statement that only adds detail, or is
          about a different case, does not contradict.
        - "new": neither.

        For "duplicate" and "contradicts", give the id of that existing fact in
        existing_fact_id; otherwise null. For "contradicts", explain in one or two sentences, in
        the requested language, what the conflict is, in terms of what the two say ("the
        statement names 5 staff, the existing fact 4"). Never mention ids or numbers of facts or
        statements: the reader does not see them. Otherwise leave the explanation empty.

        For "contradicts", also say in "holds" which of the two most likely holds now, and why,
        as a last sentence of the explanation ("the document is from this week"):
        - "new": the statement. It was written later and its source carries as much weight, or
          it says itself that it changes or corrects what was so.
        - "known": the existing fact. It is more recent, or comes from a source that carries
          more weight: a core document over another document, a document over a mail.
        - "unsure": dates and sources do not tell. Never guess.
        Otherwise "holds" is "unsure".
        TEXT;
    }

    private function about(): string
    {
        return <<<'TEXT'
        Statements and facts may say what they are about (about), such as one client or project.
        A fact with scope="company" holds for the whole company. There is one more verdict:
        - "exception": the statement is about something in particular, and says something else on
          the same matter than a fact with scope="company". Both hold: the statement for what it
          is about, the fact for everything else. Give the id of that fact, and explain in one
          sentence how the statement differs from the rule.
        A statement that is about something in particular never contradicts a fact with
        scope="company", and is never a duplicate of it, not even when both say the same: that
        is "new". It can contradict or repeat a fact that is about the same thing. Look at those
        first.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'verdicts' => $schema->array()->items(
                $schema->object([
                    'id' => $schema->string()->required(),
                    'verdict' => $schema->string()->enum(['new', 'duplicate', 'contradicts', ...($this->entities ? ['exception'] : [])])->required(),
                    'existing_fact_id' => $schema->integer()->nullable()->required(),
                    'explanation' => $schema->string()->required(),
                    'holds' => $schema->string()->enum(['new', 'known', 'unsure'])->required(),
                ])->withoutAdditionalProperties()
            )->required(),
        ];
    }
}
