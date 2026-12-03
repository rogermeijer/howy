import type { Misfit } from './knowledge';
import type {
    AnswerRating,
    EmailIntent,
    InterpretationSource,
    InterpretedStatement,
    KeptOut,
    ReadingDecision,
    ReplyStatus,
} from './interpretations';

/** Mirrors App\Enums\RunKind. */
export type RunKind = 'read' | 'answer' | 'learn' | 'link' | 'correct';

/** Mirrors App\Enums\RunStatus. */
export type RunStatus =
    | 'queued'
    | 'running'
    | 'action_required'
    | 'done'
    | 'failed'
    | 'cancelled';

/** Mirrors App\Enums\RunOutcome. */
export type RunOutcome =
    | 'answered'
    | 'not_found'
    | 'suggested'
    | 'unsure'
    | 'added'
    | 'duplicate'
    | 'conflict'
    | 'published'
    | 'rejected'
    | 'replaced'
    | 'linked'
    | 'corrected'
    | 'no_action';

export type RunStepView = {
    step: string;
    label: string;
    status: 'running' | 'succeeded' | 'failed' | 'skipped' | 'waiting';
    attempts: number;
    startedAt: string | null;
    finishedAt: string | null;
    error: string | null;
    /** How a step that waited for someone was settled, and by whom. */
    resolution:
        | 'approved'
        | 'rejected'
        | 'mixed'
        | 'handled'
        | 'withdrawn'
        | null;
    resolvedBy: string | null;
    meta: Record<string, unknown>;
};

/** Where a run stands, as a tag says it. */
export type RunState = {
    status: RunStatus;
    statusLabel: string;
    outcome: RunOutcome | null;
    outcomeLabel: string | null;
};

/** One piece of work of Howy's: App\Services\Runs\RunPresenter. */
export type RunView = RunState & {
    id: number;
    kind: RunKind;
    kindLabel: string;
    trigger: string;
    triggerLabel: string;
    triggeredBy: string | null;
    title: string | null;
    error: string | null;
    /** The step it waits for someone in, or null. */
    waitsFor: string | null;
    isCurrent: boolean;
    createdAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    email: { id: number; subject: string | null; from: string | null } | null;
    document: {
        id: number;
        title: string;
        versionId: number;
        versionNumber: number;
        status: string;
    } | null;
    /** The mail that brought the document it learns from. */
    from: { id: number; subject: string | null } | null;
    canRerun: boolean;
    steps: RunStepView[];
};

/** Behind a run's steps: App\Services\Runs\RunDetails. */
export type RunDetails = {
    reading: {
        from: string | null;
        receivedAt: string | null;
        text: string | null;
        intent: EmailIntent | null;
        intentLabel: string | null;
        confidence: number | null;
        modeLabel: string;
        senderAccessLabel: string;
        language: string | null;
        summary: string | null;
        /** Why the model read it so; null from before it was kept. */
        reasoning: string | null;
        decisions: ReadingDecision[];
        context: { id: number; subject: string | null }[];
        attachments: {
            index: number;
            filename: string;
            decision: string | null;
            decisionLabel: string | null;
            reason: string | null;
            documentId: number | null;
            /** Known, but not in the knowledge base. */
            unapproved: boolean;
            emailId: number;
            keptOut: KeptOut | null;
            /** Can be fetched from the mailbox again. */
            canAdd: boolean;
        }[];
    } | null;
    answer: {
        question: string;
        answer: string | null;
        language: string | null;
        /** What it was answered for; nothing is everything. */
        about: { id: number; name: string }[];
        confidence: number | null;
        minConfidence: number;
        gaps: string | null;
        reasoning: string | null;
        citations: InterpretationSource[];
        /** Found but not cited; null from before it was kept. */
        leftOut: InterpretationSource[] | null;
        rating: AnswerRating | null;
        ratingLabel: string | null;
        ratingNote: string | null;
        ratedAt: string | null;
    } | null;
    statements: InterpretedStatement[];
    document: {
        summary: string | null;
        misfit: Misfit | null;
        pages: number | null;
        sections: number;
        facts: number;
        conflicts: {
            id: number;
            statement: string;
            existing: string | null;
            explanation: string | null;
        }[];
    } | null;
    reply: {
        status: ReplyStatus;
        statusLabel: string;
        skipReason: string | null;
        error: string | null;
        recipients: string[];
        sentAt: string | null;
        text: string;
    } | null;
    /** Model calls, taken together per step and model; super-admins only. */
    calls: {
        /** The one call, for its page in the super-admins' log. */
        id: number | null;
        step: string;
        label: string;
        model: string;
        calls: number;
        failed: number;
        inputTokens: number;
        outputTokens: number;
        costMicros: number;
        latencyMs: number | null;
    }[];
};

/** For whom a run learned or answered: App\Services\Runs\RunClaims. */
export type RunClaims = {
    /** Claims about one or more clients or projects, most first; a name ending in ? waits to be placed. */
    about: { names: string[]; count: number }[];
    /** Claims about nothing in particular: the whole organisation. */
    organisation: number;
    /** Exceptions to a rule of the whole organisation. */
    exceptions: number;
    conflicts: number;
    /** Already known, so they add nothing. */
    known: number;
    /** Whom an answer was for. */
    for: string[];
    /** Names nobody placed yet, with Howy's guess. */
    unplaced: { name: string; guess: string | null }[];
};

/** A run on its own page. */
export type DetailedRun = RunView & {
    details: RunDetails;
    claims?: RunClaims | null;
};

/** The sheet over a timeline for one run: App\Services\Inbox\RunSheet. */
export type RunSheetData = {
    run: DetailedRun;
    earlier: DetailedRun[];
    /** For super-admins only. */
    cost: { calls: number; tokens: number; costMicros: number } | null;
};
