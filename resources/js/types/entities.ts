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
