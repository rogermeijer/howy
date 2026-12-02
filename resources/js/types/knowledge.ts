import type { InterpretedStatement } from './interpretations';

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
    /** The version that answers; null while the first one waits for approval. */
    publishedVersion: { id: number; number: number } | null;
    /** The newest version, published or not. */
    version: DocumentVersionSummary | null;
};

export type TopicKind = 'theme' | 'project' | 'party';

export type TopicFolder = {
    id: number;
    name: string;
    kind: TopicKind;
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

export type FactStatus = 'core' | 'supplementary' | 'expired' | 'proposed';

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
    verdict: 'new' | 'duplicate' | 'conflict' | 'unchecked' | 'carried' | null;
    /** The known fact it repeats or contradicts. */
    known: NonNullable<JudgedFact['existing']> | null;
    /** Why it contradicts the known fact. */
    explanation: string | null;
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

/** A fact of a version waiting for approval, with where it is in the document. */
export type ReviewFact = {
    id: number;
    statement: string;
    sectionId: number | null;
    heading: string | null;
    /** Left out by a reviewer: not added on approval. */
    omitted?: boolean;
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

export type VersionReview = {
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
    misfit: Misfit | null;
    facts: {
        new: number;
        duplicate: number;
        conflict: number;
        unchecked: number;
        expire: number;
    };
    conflicts: JudgedFact[];
    duplicates: JudgedFact[];
    newFacts: ReviewFact[];
    uncheckedFacts: ReviewFact[];
    expiring: ExpiringFact[];
    staying: StayingFact[];
    /** Said word for word again in a changed section: carries on as it is. */
    carried: ReviewFact[];
    folders: { id: number; name: string; isNew: boolean }[];
};

/** A processed document version in the approvals list. */
export type ApprovalDocument = {
    documentId: number;
    versionId: number;
    title: string;
    filename: string;
    versionNumber: number;
    /** The live version it would replace, or null for a new document. */
    replaces: number | null;
    /** An upload that looks like a document already there. */
    hint: {
        kind: 'similar' | 'same_content';
        title: string | null;
    } | null;
    misfit: Misfit | null;
    sources: Pick<
        DocumentSourceView,
        'kind' | 'user' | 'emailId' | 'subject' | 'from'
    >[];
    error: string | null;
    processedAt: string | null;
};

/** What one mail or upload set off that waits, in the approvals list. */
export type ApprovalGroup = {
    id: number;
    /** The mail it came with; null for an upload. */
    mail: {
        emailId: number;
        subject: string | null;
        from: string | null;
        receivedAt: string | null;
        summary: string | null;
    } | null;
    documents: ApprovalDocument[];
    statements: InterpretedStatement[];
};

/** A new fact with the known one it duplicates or contradicts. */
export type JudgedFact = {
    id: number;
    statement: string;
    explanation: string | null;
    sectionId: number | null;
    heading: string | null;
    /** What a reviewer chose so far, kept until approval. */
    choice?: 'new' | 'keep' | null;
    existing: {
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
    } | null;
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
