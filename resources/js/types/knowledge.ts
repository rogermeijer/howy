import type { EntityChip } from './entities';
import type { InterpretedStatement, KeptOut } from './interpretations';

export type ProcessingStatus =
    | 'queued'
    | 'extracting'
    | 'structuring'
    | 'contextualizing'
    | 'embedding'
    | 'searchable'
    | 'enriching'
    | 'review'
    | 'ready'
    | 'failed'
    | 'rejected';

export type DocumentType =
    | 'handbook'
    | 'policy'
    | 'manual'
    | 'documentation'
    | 'correspondence'
    | 'other';

export type DocumentVersionSummary = {
    id: number;
    number: number;
    filename: string;
    mimeType: string;
    sizeBytes: number;
    pageCount: number | null;
    status: ProcessingStatus;
    error: string | null;
    isApproved: boolean;
    createdAt: string | null;
};

export type KnowledgeDocument = {
    id: number;
    title: string;
    type: DocumentType;
    isCore: boolean;
    language: string;
    effectiveDate: string | null;
    updatedAt: string | null;
    uploadedBy: string | null;
    /** Set aside as a whole: kept and shown, counted nowhere. */
    ignored: boolean;
    /** The version that answers; null while the first one waits for approval. */
    publishedVersion: { id: number; number: number } | null;
    /** The newest version, published or not. */
    version: DocumentVersionSummary | null;
};

export type TopicFolder = {
    id: number;
    name: string;
    isNew: boolean;
    updatedAt: string | null;
    sourcesCount?: number;
};

export type Option = { value: string; label: string };

export type SectionChange = 'unchanged' | 'changed' | 'added';

export type SectionNode = {
    id: number;
    parentId: number | null;
    level: number;
    heading: string | null;
    pageFrom: number | null;
    pageTo: number | null;
    change: SectionChange;
    tokenCount: number;
    chunksCount: number;
    factsCount: number;
};

export type ChunkView = {
    id: number;
    kind: 'text' | 'table' | 'list';
    content: string;
    context: string | null;
    pageFrom: number | null;
    pageTo: number | null;
    tokenCount: number;
    embedded: boolean;
    isCurrent: boolean;
};

export type FactStatus =
    | 'core'
    | 'supplementary'
    | 'expired'
    | 'proposed'
    | 'ignored';

/** One place a fact is stated. */
export type FactSourceView = {
    kind: 'document' | 'mail';
    title: string;
    documentId: number | null;
    versionNumber: number | null;
    sectionId: number | null;
    headingPath: string | null;
    pageFrom: number | null;
    emailId: number | null;
    /** Its document was removed and the fact kept. */
    removed: boolean;
};

export type FactView = {
    id: number;
    statement: string;
    status: FactStatus;
    validFrom: string | null;
    validUntil: string | null;
    pageFrom: number | null;
    /** Every place it is stated, the cited one first. */
    sources: FactSourceView[];
    /** Waiting for approval: how it compares with what is known. */
    verdict:
        | 'new'
        | 'duplicate'
        | 'conflict'
        | 'exception'
        | 'unchecked'
        | 'carried'
        | null;
    /** The known fact it repeats or contradicts. */
    known: KnownFact | null;
    /** Why it contradicts the known fact. */
    explanation: string | null;
    /** What it is about; nothing is the whole organisation. */
    entities: EntityChip[];
    /** Set aside: kept and shown, counted nowhere. */
    ignored: {
        by: string | null;
        at: string | null;
        withDocument: boolean;
    } | null;
};

export type SectionDetail = {
    id: number;
    heading: string | null;
    headingPath: string;
    pageFrom: number | null;
    pageTo: number | null;
    change: SectionChange;
    summary: string | null;
    chunks: ChunkView[];
    facts: FactView[];
    topics: { id: number; name: string; origin: 'ai' | 'manual' }[];
};

export type VersionOption = {
    id: number;
    number: number;
    filename: string;
    status: ProcessingStatus;
    isApproved: boolean;
    isCurrent: boolean;
    createdAt: string | null;
    isPdf: boolean;
};

/** What approving a version would change, for the administrator who decides. */
export type DocumentSourceView = {
    kind: 'upload' | 'mail';
    filename: string;
    user: string | null;
    emailId: number | null;
    subject: string | null;
    from: string | null;
    context: string | null;
    createdAt: string | null;
};

/** A fact of the previous version that carries on as it is. */
export type CarriedFact = {
    id: number;
    statement: string;
    sectionId: number | null;
    heading: string | null;
};

/** A fact of the previous version that expires when this one is approved. */
export type ExpiringFact = {
    id: number;
    statement: string;
    sectionId: number | null;
    heading: string | null;
    /** Its section is not in the new version at all (else it changed). */
    sectionRemoved: boolean;
    /** The new fact that takes its place, if any. */
    replacedBy: string | null;
};

/** A fact of the previous version that stays because something else states it too. */
export type StayingFact = {
    id: number;
    statement: string;
    /** Where it is cited from once this version is approved. */
    source: FactSourceView;
};

/** What the knowledge base is about, as Howy or an administrator wrote it. */
export type KnowledgeProfile = {
    text: string | null;
    isManual: boolean;
    /** Handed back to Howy, who has not written it anew yet. */
    isBeingWritten: boolean;
    writtenAt: string | null;
    writtenBy: string | null;
    maxLength: number;
};

/** Why a document may not belong in the knowledge base. */
export type Misfit = {
    verdict: 'doubtful' | 'misfit';
    label: string;
    reason: string | null;
    /** How many sections it has, and how many do not belong. */
    sections: number;
    unfitting: number;
    headings: string[];
};

/** A known fact a new one duplicates or contradicts, and where it is from. */
export type KnownFact = {
    statement: string;
    status: FactStatus;
    source:
        | { type: 'email'; id: number; title: string }
        | {
              type: 'document';
              id: number | null;
              title: string;
              versionNumber: number | null;
          };
};

/** One thing a contribution would add, and whether it goes in. */
export type ContributionClaim = {
    /** s12 a statement of the mail, f34 a fact of a document. */
    key: string;
    statement: string;
    leftOut: boolean;
    /** Left out whatever is chosen: with its section, say. */
    forced: boolean;
    suggestion: 'add' | 'omit' | 'new' | 'keep' | null;
    /** Why Howy would leave it out. */
    reason: string | null;
    /** Where else in the contribution the same is said. */
    also: string[];
    fromHistory: boolean;
    corrects: string | null;
    /** Not compared with what is known. */
    unchecked: boolean;
    /** What it is about; nothing is the whole organisation. */
    about: { id: number; name: string }[];
    /** The rule of the whole organisation it differs from: both hold. */
    exception: { rule: KnownFact; explanation: string | null } | null;
    factId: number | null;
    documentId: number | null;
};

/** Mirrors App\Enums\MentionAnswer. */
export type MentionAnswer = 'existing' | 'new' | 'own' | 'outside' | 'none';

/** A name in a contribution, and what it is. */
export type ContributionQuestion = {
    id: number;
    mention: string;
    /** The sentence it stands in. */
    context: string | null;
    reason: string | null;
    typeId: number | null;
    /** Another organisation: what is it to us? */
    organisation: boolean;
    suggestion: MentionAnswer | null;
    certain: boolean;
    suggested: { id: number; name: string; type: string } | null;
    newName: string | null;
    candidates: { id: number; name: string; type: string }[];
    choice: MentionAnswer | null;
    /** What counts now: the choice, else the suggestion. */
    answer: MentionAnswer | null;
    entity: { id: number; name: string; type: string } | null;
    chosenName: string | null;
    chosenTypeId: number | null;
    remember: boolean;
    /** It is written as it is called already. */
    isName: boolean;
    /** Someone has to choose. */
    open: boolean;
    /** What is about it is being judged again. */
    judging: boolean;
    statements: number;
    facts: number;
    documents: string[];
    /** What it stands in, of what is known already. */
    samples: string[];
};

/** Everything of a contribution that contradicts one known fact. */
export type ContributionConflict = {
    knownId: number;
    claims: {
        key: string;
        statement: string;
        from: string;
        about: { id: number; name: string }[];
        factId: number | null;
        documentId: number | null;
    }[];
    known: KnownFact;
    /** The known fact is from this contribution too. */
    rival: string | null;
    explanation: string | null;
    suggestion: 'new' | 'keep' | null;
    choice: 'new' | 'keep' | null;
    decision: 'new' | 'keep' | null;
};

/** A section of a document, with what it would add. */
export type ContributionGroup = {
    key: string;
    sectionId: number;
    heading: string;
    change: string;
    leftOut: boolean;
    suggestion: 'add' | 'omit';
    reason: string | null;
    facts: ContributionClaim[];
};

/** A document of a contribution, and what approving it changes. */
export type ContributionDocument = {
    versionId: number;
    documentId: number;
    title: string;
    filename: string;
    versionNumber: number;
    replaces: number | null;
    previousVersionId: number | null;
    /** No earlier version to compare with. */
    firstVersion: boolean;
    uploadedBy: string | null;
    sources: DocumentSourceView[];
    summary: string | null;
    error: string | null;
    sections: {
        unchanged: number;
        changed: number;
        added: number;
        removed: number;
    };
    placement: {
        kind: 'new' | 'version' | 'similar' | 'same_content';
        document_id?: number | null;
        version_number?: number | null;
        score?: number | null;
        reason?: string | null;
        title?: string | null;
    } | null;
    /** What it is about as a whole. */
    about: { id: number; name: string }[];
    misfit: Misfit | null;
    leftOut: boolean;
    forced: boolean;
    suggestion: 'add' | 'omit';
    reason: string | null;
    /** Kept out before; now it is asked once more. */
    turnedDown: { by: string | null; at: string | null } | null;
    groups: ContributionGroup[];
    known: { id: number; statement: string; existing: KnownFact | null }[];
    factsCount: number;
    expiring: ExpiringFact[];
    staying: StayingFact[];
    carried: CarriedFact[];
    folders: { id: number; name: string; isNew: boolean }[];
};

/** Something that came along, and where it stands. */
export type ContributionItem = {
    kind: 'text' | 'document' | 'attachment';
    title: string | null;
    state:
        | 'processing'
        | 'waiting'
        | 'failed'
        | 'done'
        | 'approved'
        | 'rejected'
        | 'known'
        | 'elsewhere'
        | 'left_out';
    reason: string | null;
    facts?: number;
    runId?: number;
    documentId?: number | null;
    versionId?: number;
    label?: string | null;
    position?: number;
    emailId?: number;
    canAdd?: boolean;
    keptOut?: KeptOut | null;
    elsewhere?: { runId: number; title: string | null } | null;
};

/** What the sender asked to change about something taken from their mail. */
export type ContributionRequest = {
    id: number;
    emailId: number;
    statement: string;
    review: string | null;
    choice: 'withdraw' | 'correct' | null;
    correction: string | null;
    at: string | null;
};

/** What one mail or upload brought, as its check page shows it. */
export type Contribution = {
    runId: number;
    waits: boolean;
    title: string | null;
    mail: {
        emailId: number;
        from: string | null;
        receivedAt: string | null;
        summary: string | null;
        text: string | null;
    } | null;
    /** Found in what is known already. */
    find: boolean;
    upload: { by: string | null; at: string | null } | null;
    brought: ContributionItem[];
    questions: ContributionQuestion[];
    /** Kinds a new one can be of. */
    entityTypes: { id: number; name: string }[];
    judging: boolean;
    conflicts: ContributionConflict[];
    text: {
        facts: ContributionClaim[];
        known: { statement: string; existing: KnownFact | null }[];
    } | null;
    documents: ContributionDocument[];
    requests: ContributionRequest[];
    counts: {
        in: number;
        replaced: number;
        out: number;
        open: number;
        openQuestions: number;
        expire: number;
        documentsOut: number;
    };
    /** A fingerprint per part: what is approved is what was seen. */
    seen: Record<string, string>;
    decided: {
        title: string | null;
        resolution: string | null;
        by: string | null;
        at: string | null;
        documentId: number | null;
        statements: InterpretedStatement[];
    }[];
};

/** A contribution in the list of what waits for approval. */
export type ContributionRow = {
    runId: number;
    title: string | null;
    from: string | null;
    uploadedBy: string | null;
    at: string | null;
    documents: {
        title: string | null;
        replaces: number | null;
        misfit: string | null;
    }[];
    statements: number;
    facts: number;
    conflicts: number;
    open: number;
    processing: number;
    requests: number;
    /** Found in what is known already, not brought by a mail or upload. */
    find: boolean;
    /** What something is about was corrected, and contradicts what holds there. */
    correction: boolean;
    /** Who corrected it. */
    by?: string | null;
    /** Names in it, placed or not. */
    questions: number;
};

export type TopicFact = {
    id: number;
    statement: string;
    status: FactStatus;
    validFrom: string | null;
    validUntil: string | null;
    documentId: number | null;
    documentTitle: string | null;
    versionNumber: number | null;
    sectionId: number | null;
    headingPath: string | null;
    pageFrom: number | null;
    /** Every place it is stated, the cited one first. */
    sources: FactSourceView[];
};

export type TopicSource = {
    linkId: number;
    origin: 'ai' | 'manual';
    via: string | null;
    sectionId: number;
    documentId: number;
    documentTitle: string;
    versionNumber: number;
    headingPath: string;
    pageFrom: number | null;
    summary: string | null;
};

export type FolderOption = {
    id: number;
    name: string;
    depth: number;
    path: string;
};

export type TopicDetail = TopicFolder & {
    description: string | null;
    summary: string | null;
    summaryStale: boolean;
    origin: 'ai' | 'manual';
    depth: number;
    parentId: number | null;
};

export type TopicTreeNode = TopicFolder & {
    parentId: number | null;
    depth: number;
    description: string | null;
    origin: 'ai' | 'manual';
};
