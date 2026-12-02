import type { SenderAccess } from './mailboxes';
import type { RunOutcome, RunStatus, RunView } from './runs';

/** Where a mail's run is, or that Howy left the mail alone. */
export type InterpretationStatus = RunStatus | 'skipped';

export type EmailIntent = 'question' | 'information' | 'other';

export type InterpretationMode = 'addressed' | 'copied';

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
};

export type InterpretedStatement = {
    id: number;
    statement: string;
    verdict: 'new' | 'duplicate' | 'conflict';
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

export type Interpretation = InterpretationBrief & {
    /** Null until the mail was read. */
    mode: InterpretationMode | null;
    modeLabel: string | null;
    /** What the mailbox's rules let Howy do with the sender when it arrived. */
    senderAccess: SenderAccess | null;
    senderAccessLabel: string | null;
    /** Why nothing followed, when the rules for the sender are the reason. */
    note: string | null;
    confidence: number | null;
    answerConfidence: number | null;
    answerGaps: string | null;
    summary: string | null;
    question: string | null;
    answer: string | null;
    citations: InterpretationSource[];
    statements: InterpretedStatement[];
    /** What followed from the mail or not, and why. */
    decisions: ReadingDecision[];
    /** Earlier mails of the thread that were read along. */
    context: { id: number; subject: string | null }[];
    replyStatus: ReplyStatus;
    replyStatusLabel: string;
    replyText: string | null;
    replyRecipients: string[];
    repliedAt: string | null;
    ratingNote: string | null;
    ratedAt: string | null;
    error: string | null;
    processedAt: string | null;
    /** Its reading, what that set off and the documents that came with it. */
    runs: RunView[];
};

export type ReadingDecision = {
    action: 'answer' | 'learn' | 'history';
    taken: boolean;
    reason: string;
    reasonLabel: string;
};

/** An attachment of a mail and what became of it. */
export type MailAttachment = {
    index: number;
    filename: string;
    size: number;
    decision: string | null;
    reason: string | null;
    canAdd: boolean;
    document: {
        id: number;
        title: string;
        versionNumber: number;
        status: string;
    } | null;
};
