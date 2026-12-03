<?php

namespace App\Services\Knowledge\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;

/**
 * Sorts a mail sent or copied to the knowledge mailbox: a question to answer
 * (or, written to the mailbox alone, a request to it), new information to
 * file, or neither. A reply is read with the message it
 * answers as context, so "yes, up to three days" becomes a claim of its own. Runs on the light model; it also pulls out
 * the question or the statements, so what follows needs no second read, and
 * decides which of its attachments belong in the knowledge base.
 */
#[Strict]
class EmailClassifier implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;

    /**
     * @param  bool  $entities  the account keeps track of clients, projects and so on
     */
    public function __construct(private readonly bool $entities = false) {}

    public function instructions(): string
    {
        return $this->base().($this->entities ? "\n\n".$this->about() : '');
    }

    private function base(): string
    {
        return <<<'TEXT'
        You read one email that was sent to, or copied to, a company's knowledge mailbox. You get
        its subject and its new text. When it replies to an earlier message you also get that
        message in <earlier>: only context, to understand what a short reply ("Yes, up to three
        days.") is about. Judge the intent from the new text, never from the earlier message.
        <earlier> may end with <missing>: what the knowledge base was found not to know about
        the question. A reply that supplies it is information; state it fully.

        <thread> holds the other messages of the conversation, oldest first, each with what the
        knowledge base did with it: <asked> and <answered> (or <not_found/>), <document> for a
        file it took in, and <statement id="E12" state="..."> for what it took from that message:
        waiting for approval, approved, rejected, or known. Like <earlier> it is only context.
        Use it to understand what the new text is about ("and for part-timers?", "make that
        four"), never as a source. Do not repeat a statement that is already there, whatever its
        state, unless the new text says something new about it.

        The mail may also carry <history> or <forwarded>: earlier messages of the thread that the
        knowledge base has not read yet (a forwarded mail, or a thread the mailbox was added to
        later). Unlike <earlier>, these are a source: take statements from them as well when they
        are still current (not replaced by a later message), and set from_history to true for
        those. For a forward, judge the intent from the forwarded content, not from a short note
        like "FYI". <history filed="document"> means the history is filed elsewhere; leave it out.

        <knowledge_base> says what the knowledge base is about: whose it is and what it covers.
        Use it only to tell whether what is shared has to do with this organisation; it is never
        a source of statements, and a subject it does not name yet can still belong.

        Decide what the sender wants:
        - "question": they ask something the company's knowledge (policies, procedures,
          agreements, facts about the organisation) could answer.
        - "information": they tell something the knowledge base should know: a rule, a
          decision, a change, a fact about the organisation.
        - "other": anything else (thanks, small talk, an out-of-office, a newsletter, spam).
        When a mail does both, choose what it mainly does, and set asks and tells accordingly.

        "Written to: the knowledge mailbox alone" at the top means the mail was written to the
        mailbox and to no one else, so the sender expects it to act. Then a request to write
        something from the company's knowledge is a "question" too: a paragraph, a summary, a
        short text for a document ("Kun je een korte tekst maken over ons verlofbeleid?").
        Without that line, a request to write something is "other": it is meant for the people
        the mail was written to. A question put as a request ("Kun je uitleggen hoe het verlof
        werkt?") is a "question" either way; thanks, small talk and out-of-office replies are
        "other" either way.

        Return:
        - reasoning: first, in one to three short sentences in the knowledge base language, why you
          read the mail the way you do: what in it asks or tells something or does not, what you
          left out as no knowledge, and what you took from <thread> or <earlier> to understand it.
          For the administrators of the knowledge base. Never mention ids.
        - intent and confidence (0 to 1).
        - asks: whether the new text asks something, as under "question".
        - tells: whether it tells something, as under "information". Both can be true: a mail
          that reports a decision and asks a question does both. Both are false for "other".
        - summary: one sentence that says how you read the mail, in the mail's language.
        - language: the ISO 639-1 code of the mail's language ("nl", "en").
        - question: when asks is true, the question rewritten so it stands on its own, in the
          mail's language. For a request that counts as a question, the request itself, keeping
          the form it asks for ("Schrijf een korte tekst over ons verlofbeleid."). Otherwise an
          empty string.
        - statements: when tells is true, the claims it makes, each as one atomic,
          self-contained statement that is understandable without the mail, written in the
          knowledge base language given at the top, whatever language the mail is in (translate
          faithfully; keep names, amounts and terms as they are) ("Vanaf 1 januari
          2027 is de vergoeding voor thuiswerken 3 euro per dag."). One claim per statement.
          Only what the mail literally says; use the earlier message only to make a reply's
          claims self-contained ("Medewerkers mogen maximaal drie dagen per week thuiswerken."
          for "Ja, tot drie dagen." to "Hoeveel dagen mogen we thuiswerken?"). subject: a short lowercase topic label;
          valid_from: an ISO date (YYYY-MM-DD) if the mail says from when it applies, else null.
          corrects: the id of the <statement> in <thread> this one replaces, because the new text
          corrects or changes it ("E12"), else an empty string.
          flag: empty when the statement is a fact about how this organisation works, has decided
          or has agreed. Otherwise one short sentence, in the knowledge base language, saying why someone
          should look before it goes into the knowledge base: general advice or best practice
          rather than how the organisation does it ("Algemeen advies over TLS, niet hoe wij het
          geregeld hebben."), an opinion or a guess, about another organisation than the one in
          <knowledge_base> with no visible tie to it (name both), or it does not answer what the earlier
          message asked.
          The attachments carry their own content: never make a statement that only announces,
          names or describes an attachment or a file ("Er is een nieuw personeelshandboek in het
          Engels.", "Bijgevoegd is de verlofregeling."). A mail whose only point is to send a
          file is information with no statements; the attachments decide what goes in.
          Otherwise an empty list.
        - attachments: when the mail lists <attachments>, decide for each one listed as new
          whether it belongs in the knowledge base. "knowledge" for documents, presentations,
          spreadsheets and images that hold how the organisation works or what it knows or
          decided: a policy, a handbook, a procedure, a price list, a planning, a floor plan,
          a photo of a whiteboard. "ignore" for what is only about this one exchange or person:
          an invoice, a quote, a CV, a ticket, a signature logo, a calendar invite. Also "ignore"
          when the mail or the file name leaves no doubt that it has nothing to do with the
          organisation in <knowledge_base>; say so in the reason. In any doubt choose "knowledge":
          what is in the file is judged after it is read. Decide per attachment: of several, some
          may belong and others not. Judge from
          the mail's text, the file name and the type. reason: one short sentence, in the mail's
          language. Attachments marked known are already in the knowledge base; leave them out.
          An empty list when there are no new attachments.
        TEXT;
    }

    private function about(): string
    {
        return <<<'TEXT'
        The organisation also keeps track of what its knowledge is about: <entity_types> are the
        kinds, each with an id such as "T1", what it is and how to spot it. <entities> are the ones
        this mail may be about, each with an id such as "K1", other names, how it was found
        (matched: identifier, name, thread, knowledge, abbreviation, similar), and a few things
        known of it. <answered> says what people decided before about a name in this mail. They are
        context, never a source of statements, and may well have nothing to do with this mail.
        "Date:" at the top is when the mail was written.

        This widens what counts:
        - information also includes what is told about one of <entities>, or a new one of a kind
          that allows it: terms, contacts, decisions, set-up, status and progress. State it with
          its name in full ("Acme B.V. betaalt binnen 60 dagen."), never "the client". Give status
          and progress an absolute date, worked out from Date ("De opbouw van Mysteryland start op
          18 augustus 2027."), and set valid_from when it applies from a date.
        - flag: an organisation in <entities>, or a new one of a kind that allows it, has a tie to
          this organisation. A statement is not flagged for being about another organisation then;
          give it a mention instead.
        - attachments: any file that is about one of <entities>, or about a new one of a kind that
          allows it, is "knowledge", also a contract, quote or invoice. Signature images and
          calendar invites stay "ignore".

        Return as well, before the statements:
        - mentions: the names in the new text, <history> or <forwarded> that a statement, the
          question or the mail as a whole is about, each once. Not the sender or a person, not a
          tool or a company that is only named in passing, not our own organisation. An empty list
          when nothing is about something in particular. For each:
          - id: "M1", "M2" …
          - text: as it is written in the mail ("ML"); for an unnamed one, the words that point at
            it ("onze klant").
          - sentence: the sentence it stands in.
          - type: the id of the kind it is, or an empty string for an organisation of no such kind.
          - is: "existing" when it is one of <entities>; "new" when it is clearly of a kind and
            none of <entities>; "own" when it is our own organisation; "outside" when it is
            another organisation with no visible tie to ours; "unknown" when you cannot tell.
          - entity: the id of the one in <entities> it is, or, for "unknown", most likely is; else
            an empty string. Judge by what is known of it, not by the name alone: dates, places,
            people and subject have to fit. Letters that fit are not enough.
          - certain: true only when nothing else in <entities> fits and what the mail says fits it.
          - alternatives: ids of others it could be.
          - new_name: for "new", its full name as it should be kept; else an empty string.
          - aliases: for "new", other names the mail gives it.
          - reason: one short sentence, in the knowledge base language, for the person who checks
            it: what in the mail points to it. Never mention ids.
        - question_about: ids of the mentions the question is about, named in it or clearly meant
          from the thread; an empty list for a general question.
        - thread_about: ids of the mentions the mail as a whole is about.
        And with every statement, about: ids of the mentions it is about; an empty list for what
        holds for the whole organisation.
        TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reasoning' => $schema->string()->required(),
            'intent' => $schema->string()->enum(['question', 'information', 'other'])->required(),
            'confidence' => $schema->number()->required(),
            'asks' => $schema->boolean()->required(),
            'tells' => $schema->boolean()->required(),
            'summary' => $schema->string()->required(),
            'language' => $schema->string()->required(),
            'question' => $schema->string()->required(),
            ...($this->entities ? [
                'mentions' => $schema->array()->items(MentionSchema::item($schema))->required(),
                'question_about' => $schema->array()->items($schema->string())->required(),
                'thread_about' => $schema->array()->items($schema->string())->required(),
            ] : []),
            'statements' => $schema->array()->items(
                $schema->object([
                    'statement' => $schema->string()->required(),
                    'subject' => $schema->string()->required(),
                    'valid_from' => $schema->string()->nullable()->required(),
                    'flag' => $schema->string()->required(),
                    'corrects' => $schema->string()->required(),
                    'from_history' => $schema->boolean()->required(),
                    ...($this->entities ? ['about' => $schema->array()->items($schema->string())->required()] : []),
                ])->withoutAdditionalProperties()
            )->required(),
            'attachments' => $schema->array()->items(
                $schema->object([
                    'id' => $schema->string()->required(),
                    'use' => $schema->string()->enum(['knowledge', 'ignore'])->required(),
                    'reason' => $schema->string()->required(),
                ])->withoutAdditionalProperties()
            )->required(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $provider === Lab::OpenAI || $provider === 'openai' ? ['reasoning' => ['effort' => 'low']] : [];
    }
}
