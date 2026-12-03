<?php

namespace App\Enums;

/**
 * One recorded step of a run: of reading a mail, of answering, of learning
 * from a text or a document, or waiting for someone to confirm.
 */
enum RunStepType: string
{
    // Reading a mail.
    case Attachments = 'attachments';
    case Thread = 'thread';

    /** Which client, project and so on it may be about. */
    case Entities = 'entities';

    case Classify = 'classify';

    // Answering.
    case Search = 'search';
    case Answer = 'answer';
    case Reply = 'reply';

    // Learning from statements.
    case Check = 'check';
    case Propose = 'propose';

    // Learning from a document.
    case Extract = 'extract';

    /** Held against what is known: the same text, or a new version of a document. */
    case Place = 'place';

    case Structure = 'structure';
    case Contextualize = 'contextualize';
    case Embed = 'embed';
    case Enrich = 'enrich';
    case Topics = 'topics';
    case EmbedFacts = 'embed_facts';

    /** Each new fact held against the facts already known. */
    case Reconcile = 'reconcile';

    /** The document as a whole held against what the knowledge base is about. */
    case Fit = 'fit';

    // Finding what is known already.
    case Link = 'link';

    // Correcting what something is about.
    case Correct = 'correct';

    // Waiting for a person.
    case ConfirmPublish = 'confirm_publish';
    case ConfirmStatements = 'confirm_statements';

    /** Whether something known already is about a client, a project and so on. */
    case ConfirmEntities = 'confirm_entities';

    /** It contradicts what holds where it goes. */
    case ConfirmCorrection = 'confirm_correction';

    /** The sender asked to change what was taken from their mail. */
    case ConfirmSenderRequest = 'confirm_sender_request';

    public function label(): string
    {
        return match ($this) {
            self::Attachments => __('Attachments looked at'),
            self::Thread => __('Thread read along'),
            self::Entities => __('What it is about'),
            self::Classify => __('Email understood'),
            self::Search => __('Knowledge base searched'),
            self::Answer => __('Answer worded'),
            self::Reply => __('Reply'),
            self::Check => __('Held against what is known'),
            self::Propose => __('Facts proposed'),
            self::Extract => __('Read text'),
            self::Place => __('Compared with what is known'),
            self::Structure => __('Sections and chunks'),
            self::Contextualize => __('Context lines'),
            self::Embed => __('Index (embeddings)'),
            self::Enrich => __('Summaries and facts'),
            self::Topics => __('Folders'),
            self::EmbedFacts => __('Index facts'),
            self::Reconcile => __('Facts checked against what is known'),
            self::Fit => __('Held against what the knowledge base is about'),
            self::Link => __('Looked for what is known already'),
            self::Correct => __('Held against where it goes'),
            self::ConfirmEntities => __('Approval of what it is about'),
            self::ConfirmCorrection => __('Approval of the correction'),
            self::ConfirmPublish => __('Approval of the document'),
            self::ConfirmStatements => __('Approval of the statements'),
            self::ConfirmSenderRequest => __('Request of the sender'),
        };
    }

    public function isConfirmation(): bool
    {
        return in_array($this, [self::ConfirmPublish, self::ConfirmStatements, self::ConfirmEntities, self::ConfirmCorrection, self::ConfirmSenderRequest], true);
    }
}
