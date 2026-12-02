/** Mirrors App\Enums\RunKind. */
export type RunKind = 'read' | 'answer' | 'learn';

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

/** A run on the activity page, with what it set off. */
export type RunRow = RunView & {
    children: (RunState & {
        id: number;
        kind: RunKind;
        kindLabel: string;
        title: string | null;
    })[];
};
