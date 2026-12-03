import type { Misfit } from './knowledge';
import type { RunOutcome, RunStatus } from './runs';

/** Where a mail's run is, or that Howy left the mail alone. */
export type InterpretationStatus = RunStatus | 'skipped';

export type EmailIntent = 'question' | 'information' | 'other';

export type ReplyStatus = 'none' | 'sent' | 'waiting' | 'blocked' | 'failed';

export type InterpretationBrief = {
    status: InterpretationStatus;
    statusLabel: string;
    intent: EmailIntent | null;
    intentLabel: string | null;
    outcome: RunOutcome | null;
    outcomeLabel: string | null;
    /** How whoever asked rated the answer. Mirrors App\Enums\AnswerRating. */
    rating: AnswerRating | null;
    ratingLabel: string | null;
};

export type AnswerRating = 'valuable' | 'partly' | 'outdated';

export type InterpretationSource = {
    type: 'document' | 'email';
    id: number;
    title: string;
    sectionId: number | null;
    headingPath: string | null;
    page: number | null;
    /** What it is about, by name; nothing is the whole organisation. */
    about?: string[];
};

export type InterpretedStatement = {
    id: number;
    statement: string;
    verdict: 'new' | 'duplicate' | 'conflict' | 'exception';
    factId: number | null;
    existingStatement: string | null;
    existingSource: InterpretationSource | null;
    explanation: string | null;
    /** Why someone should look before it goes in, or null. */
    flag: string | null;
    /** Taken from earlier messages of the thread that had not been read. */
    fromHistory: boolean;
    /** The earlier statement of the thread it takes the place of. */
    corrects: string | null;
    review: 'pending' | 'approved' | 'rejected' | 'replaced' | null;
    reviewedBy: string | null;
    reviewedAt: string | null;
    /** Taken back by whoever sent the mail. */
    bySender: boolean;
    /** What the sender asked about it, from the page linked in Saved! (04). */
    senderRequest: {
        choice: 'withdraw' | 'correct';
        correction: string | null;
        at: string;
        handled: boolean;
    } | null;
};

export type ReadingDecision = {
    action: 'answer' | 'learn' | 'history';
    taken: boolean;
    reason: string;
    reasonLabel: string;
};

/** An attachment of a mail and what became of it. */
/** Who kept a file out of the knowledge base, or why Howy did. */
export type KeptOut = {
    by: string | null;
    at: string | null;
    reason: string | null;
};

export type MailAttachment = {
    index: number;
    filename: string;
    size: number;
    /** Can still be fetched from the mailbox. */
    canFetch: boolean;
    /** Opens in the browser: a PDF or an image. */
    canView: boolean;
    decision: string | null;
    reason: string | null;
    canAdd: boolean;
    document: {
        id: number;
        title: string;
        versionNumber: number;
        status: string;
        keptOut: KeptOut | null;
        misfit: Misfit | null;
    } | null;
};
