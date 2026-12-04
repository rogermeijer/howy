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
 * One section in, its summary and its facts out. Facts are the claims incoming
 * mails will be checked against, so they must be self-contained and literally
 * supported by the text. A fact is one thing said of one subject: a list or a
 * table row is one fact, not one per item or cell.
 */
#[Strict]
class SectionEnricher implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;
    use ThinksAsConfigured;

    public function instructions(): string
    {
        return <<<'TEXT'
        You process one section of a document in a company's knowledge base: a handbook, a
        policy, a manual, a contract, a price list, a plan. Write the summary and the facts in
        the language the request names (the language the knowledge base is built in), whatever
        language the section is in: translate faithfully and keep names, product names, amounts
        and quoted terms as they are.

        1. summary: two to four sentences that say what the section establishes. Concrete: keep
           numbers, deadlines, amounts and names.

        2. facts: what the section lays down, each as one statement that is true and
           understandable on its own, to someone who has neither the section nor the document
           ("Medewerkers met een fulltime dienstverband hebben recht op 25 vakantiedagen per
           kalenderjaar."). Only what the text literally says: no advice, no interpretation, no
           facts about the document itself.

           What one fact is: one thing said of one subject, that someone would look up or that
           could change while everything else stays as it is.
           - A rule goes with its conditions, its exceptions and its deadline in one fact.
           - A list is one fact that names every item, never one fact per item ("De aanvraag
             bevat de naam, het e-mailadres, het telefoonnummer en de functie van de
             medewerker.").
           - A table row is one fact that says everything the row says of its subject ("De
             afdeling Inkoop staat onder leiding van J. Jansen, telt 4 medewerkers en zit in
             Zwolle.").
           - A new fact starts where another party gets the duty, or another matter begins:
             who may do something, who answers for it and what follows when it goes wrong are
             three facts, also when they stand in one sentence or one paragraph.
           Keep every number, amount, deadline, date and name the text gives. Fewer facts never
           means less of what the text says: nothing it lays down is left out.

           Name in the statement itself who or what it is about. Never "such fields", "this
           period", "the above": say which. Where the text uses a role or a defined term
           (Controller, Client, Supplier, "opdrachtgever") and the section says who or what that
           is, write the name, with the role in brackets ("Acme B.V. (Processor)"); where it
           does not, keep the role as it is written.

           For each fact:
           - quote: the words in the section that state it, copied exactly as they stand there,
             in the section's own language: the sentence, the list or the table row that
             carries it. Never translated or rephrased.
           - subject: a short lowercase topic label for the fact ("vakantiedagen", "ziekmelding").
           - valid_from: an ISO date (YYYY-MM-DD) if the text says from when it applies, else null.
           - confidence: 0 to 1, how unambiguously the text states it.
           If the request says not to extract facts, return an empty list.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'summary' => $schema->string()->required(),
            'facts' => $schema->array()->items(
                $schema->object([
                    'statement' => $schema->string()->required(),
                    'quote' => $schema->string()->required(),
                    'subject' => $schema->string()->required(),
                    'valid_from' => $schema->string()->nullable()->required(),
                    'confidence' => $schema->number()->required(),
                ])->withoutAdditionalProperties()
            )->required(),
        ];
    }
}
