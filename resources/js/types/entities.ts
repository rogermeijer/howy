import type { FactSourceView } from './knowledge';

/** Something a page is about, shown as a chip. */
export type EntityChip = {
    linkId: number;
    id: number;
    name: string;
    type: string;
};

/** The last time Howy looked for what is known already about it. */
export type EntityFind = {
    runId: number;
    active: boolean;
    failed: boolean;
    /** Someone has to say whether some of it is. */
    waits: boolean;
    looked: number;
    linked: number;
    at: string | null;
};

/** One in the picker. */
export type EntityOption = {
    id: number;
    name: string;
    typeId: number;
    type: string;
    aliases: string[];
    archived: boolean;
};

/** A kind of thing the account keeps track of, as the settings show it. */
export type EntityTypeSetting = {
    id: number;
    name: string;
    description: string | null;
    identification: string | null;
    isEnabled: boolean;
    aiMayPropose: boolean;
    count: number;
    inUse: boolean;
};

export type RelationTypeSetting = {
    id: number;
    name: string;
    inverseName: string | null;
    sharesKnowledge: boolean;
    fromTypeId: number | null;
    toTypeId: number | null;
    count: number;
};

export type EntityAwareness = {
    enabled: boolean;
    types: EntityTypeSetting[];
    relationTypes: RelationTypeSetting[];
};

/** A kind on the knowledge page, with the ones that changed last. */
export type EntityTypeCard = {
    id: number;
    name: string;
    count: number;
    recent: { id: number; name: string }[];
};

export type EntityListItem = {
    id: number;
    name: string;
    description: string | null;
    aliases: string[];
    relations: string[];
    factsCount: number;
    documentsCount: number;
    updatedAt: string | null;
};

export type EntityDetail = {
    id: number;
    name: string;
    description: string | null;
    summary: string | null;
    archived: boolean;
    type: { id: number; name: string };
    createdAt: string | null;
};

export type EntityIdentifier = {
    id: number;
    kind: string;
    kindLabel: string;
    value: string;
    addedBy: string | null;
};

export type EntityRelation = {
    id: number;
    label: string;
    sharesKnowledge: boolean;
    entity: { id: number; name: string; type: string };
};

export type EntityRelationOption = {
    id: number;
    label: string;
    inverse: boolean;
    /** The kind it goes to; null for any. */
    typeId: number | null;
    sharesKnowledge: boolean;
};

export type EntityFact = {
    id: number;
    statement: string;
    sources: FactSourceView[];
    also: { id: number; name: string }[];
    linkId: number | null;
    /** The rule of the whole organisation it is an exception to. */
    rule: string | null;
};

/** A fact on either side of a correction's conflict. */
export type CorrectionFact = {
    id: number;
    statement: string;
    status: string;
    /** What it is about; nothing is the whole organisation. */
    about: { id: number; name: string }[];
    from: string | null;
    documentId: number | null;
};

/** What a person said something is about after all: App\Services\Knowledge\Entities\CorrectionPresenter. */
export type KnowledgeCorrectionView = {
    runId: number | null;
    title: string | null;
    status: 'judging' | 'waiting' | 'applied' | 'dropped';
    waits: boolean;
    judging: boolean;
    answer: 'other' | 'company' | 'outside' | 'restore';
    what: {
        kind: 'document' | 'fact';
        title: string;
        documentId: number | null;
    };
    from: { id: number; name: string; type: string } | null;
    to: { id: number; name: string; type: string } | null;
    facts: number;
    by: string | null;
    at: string | null;
    decidedBy: string | null;
    decidedAt: string | null;
    conflicts: {
        factId: number;
        fact: CorrectionFact | null;
        /** What holds there that it contradicts; null when Howy could not judge it. */
        known: CorrectionFact | null;
        explanation: string | null;
        suggestion: 'move' | 'keep' | null;
        choice: 'move' | 'keep' | 'ignore' | null;
    }[];
    /** Conflicts nobody chose for and Howy has no suggestion for. */
    open: number;
    seen: Record<string, string>;
};
