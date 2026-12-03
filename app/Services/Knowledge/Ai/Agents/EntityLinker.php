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
 * Says which client, project and so on a document is about, and which of its
 * sections are about someone else. Its facts are not asked about one by one:
 * each is about what its section is about (DocumentEntities).
 */
#[Strict]
class EntityLinker implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;
    use ThinksAsConfigured;

    public function instructions(): string
    {
        return <<<'TEXT'
        A document was shared with a company's internal knowledge base. The company keeps track of
        what its knowledge is about. Say what this document is about.

        You get:
        - <knowledge_base>: whose knowledge base it is. That organisation is "we", "ours" here.
        - <entity_types>: the kinds it keeps track of, each with an id such as "T1", what it is and
          how to spot it. new="allowed" means a new one may be proposed.
        - <entities>: those the document may be about, each with an id such as "K1", other names,
          how it was found (matched: identifier, name, thread, knowledge, abbreviation, similar)
          and a few things known of it. They may well have nothing to do with this document.
        - <answered>: what people decided before about names that are in it. Who had a role in
          another document says nothing about this one.
        - <mails>: what whoever shared it wrote along. It often says what the document is to us
          ("de DPA van onze klant"). It is the best evidence of a tie.
        - <document>: its title, summary and sections, each section with an id such as "S3".

        First establish whose document it is: who wrote it, who it is about, and what that is to
        us. Then return:
        - mentions: the names the document as a whole or one of its sections is about, each once.
          Not a person, not a tool, not a company that is only named in passing (a subprocessor,
          a software brand), not our own organisation. An empty list when it is all about ourselves. A role
          (Controller, Processor, client, contractor, "opdrachtgever", the parties) or a blank still
          to be filled in ("[name of customer]") is not a name. Where the document says who has the
          role, mention that name: what is said of the role is about it. Where it does not, what is
          said of the role is about whoever the document as a whole is about. Only when it is about
          someone it names nowhere, mention the role itself. For each:
          - id: "M1", "M2" …
          - text: as it is written in the document.
          - role: true when the text is a role or a blank instead of a name; else false.
          - sentence: a short sentence that shows who or what it is.
          - type: the id of the kind it is, or an empty string for an organisation of no such kind.
          - is: "existing" when it is one of <entities>; "new" when it is of a kind, none of
            <entities>, and the mails or the document show a tie to us (a contract with us, a
            mail that calls it our client, work we do for it); "own" when it is our own
            organisation; "outside" when it is another organisation and nothing shows a tie to
            us; "unknown" when it has a tie but you cannot tell which or what kind.
          - entity: the id of the one in <entities> it is, or, for "unknown", most likely is; else
            an empty string. Judge by what is known of it, not by the name alone.
          - certain: true only when nothing else fits and what the document says fits it.
          - alternatives: ids of others it could be.
          - new_name: for "new", its full name as it should be kept; else an empty string.
          - aliases: for "new", other names and abbreviations the document gives it; never a role.
          - reason: one short sentence, in the language the request names, for the person who
            checks it: what shows what it is to us. Never mention ids.
        - document_about: ids of the mentions the document as a whole is about: the other party of
          a contract, whose policy or manual it is, whose project the plan is for.
        - sections: only the sections that are about someone else than the document as a whole,
          each with its id and about: ids of the mentions it is about, or an empty list when it
          plainly says how we ourselves always work. Everything said in a section you leave out
          is taken to be about what the document is about, so leave out every section of a
          contract with a client, or of its own policy, that is simply part of it. Most documents
          have none to list: return an empty list then.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'mentions' => $schema->array()->items(MentionSchema::item($schema, roles: true))->required(),
            'document_about' => $schema->array()->items($schema->string())->required(),
            'sections' => $schema->array()->items(
                $schema->object([
                    'id' => $schema->string()->required(),
                    'about' => $schema->array()->items($schema->string())->required(),
                ])->withoutAdditionalProperties()
            )->required(),
        ];
    }
}
