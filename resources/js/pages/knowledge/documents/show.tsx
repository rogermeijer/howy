import { Head, Link, router, usePoll } from '@inertiajs/react';
import {
    ExternalLink,
    EyeOff,
    FileText,
    FolderOpen,
    Undo2,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { PageHeader } from '@/components/cc/page-header';
import { ChunkCard } from '@/components/knowledge/chunk-card';
import { DocumentTypeBadge } from '@/components/knowledge/document-type-badge';
import { isProcessing } from '@/components/knowledge/labels';
import { SectionTree, changeLabels } from '@/components/knowledge/section-tree';
import { RunCard } from '@/components/runs/run-card';
import { StatusPipeline } from '@/components/knowledge/status-pipeline';
import { EntityChips } from '@/components/knowledge/entities/entity-chips';
import { MisfitNotice } from '@/components/knowledge/misfit-notice';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useFormatDate } from '@/hooks/use-format-date';
import { FactSources } from '@/components/knowledge/fact-sources';
import {
    EmailSourceChip,
    SourceChip,
} from '@/components/knowledge/source-chip';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import contributionRoutes from '@/routes/knowledge/contributions';
import documentRoutes from '@/routes/knowledge/documents';
import entityLinkRoutes from '@/routes/knowledge/entity-links';
import factRoutes from '@/routes/knowledge/facts';
import topicRoutes from '@/routes/knowledge/topics';
import type {
    EntityChip,
    FactView,
    KnowledgeDocument,
    RunView,
    SectionDetail,
    SectionNode,
    VersionOption,
    Misfit,
} from '@/types';

type Props = {
    document: KnowledgeDocument;
    versions: VersionOption[];
    version: { id: number; version_number: number } | null;
    sections: SectionNode[];
    section: SectionDetail | null;
    /** Every time the version was processed, newest first. */
    runs: RunView[];
    /** What the document as a whole is about. */
    entities: EntityChip[];
    /** Its facts that count, per entity they are about. */
    entityFacts: Record<number, number>;
    /** Set aside as a whole: kept and shown, counted nowhere. */
    ignored: { by: string | null; at: string | null } | null;
    /** What it is about is being corrected. */
    correction: {
        runId: number | null;
        waits: boolean;
        restore: boolean;
    } | null;
    entityAwareness: boolean;
    /** It waits for approval, with everything that came along with it. */
    waiting: {
        runId: number;
        subject: string | null;
        misfit: Misfit | null;
    } | null;
    canManage: boolean;
};

type Tab = 'structure' | 'processing';

const factStatusStyles = {
    core: 'bg-cc-knowledge-bg text-cc-knowledge-fg',
    supplementary: 'bg-cc-question-bg text-cc-question-fg',
    expired: 'bg-cc-raised text-cc-muted line-through',
    proposed: 'bg-cc-pending-bg text-cc-pending-fg',
    ignored: 'bg-cc-raised text-cc-muted line-through',
} as const;

const factStatusLabels = {
    core: 'Core',
    supplementary: 'Supplementary',
    expired: 'Expired',
    proposed: 'Proposed',
    ignored: 'Ignored',
} as const;

// A fact waiting for approval is told by how it compares with what is known.
const verdictStyles = {
    new: 'bg-cc-knowledge-bg text-cc-knowledge-fg',
    duplicate: 'bg-cc-raised text-cc-muted',
    conflict: 'bg-cc-action-bg text-cc-action-fg',
    exception: 'bg-cc-knowledge-bg text-cc-knowledge-fg',
    unchecked: 'bg-cc-pending-bg text-cc-pending-fg',
    carried: 'bg-cc-raised text-cc-muted',
} as const;

const verdictLabels = {
    new: 'New fact',
    duplicate: 'Already known',
    conflict: 'Conflict',
    exception: 'Exception',
    unchecked: 'Not checked',
    carried: 'Unchanged',
} as const;

export default function DocumentInspector({
    document,
    versions,
    version,
    sections,
    section,
    runs,
    entities,
    entityFacts,
    ignored,
    correction,
    entityAwareness,
    waiting,
    canManage,
}: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [tab, setTab] = useState<Tab>('structure');

    const current = versions.find((item) => item.id === version?.id);
    const processing = isProcessing(current?.status);

    const { start, stop } = usePoll(
        3000,
        {
            only: [
                'document',
                'versions',
                'sections',
                'section',
                'runs',
                'waiting',
                'entities',
                'entityFacts',
                'correction',
            ],
        },
        { autoStart: false },
    );

    useEffect(() => {
        if (processing) {
            start();
        } else {
            stop();
        }
    }, [processing, start, stop]);

    const visit = (params: { version?: number; section?: number }) =>
        router.get(
            documentRoutes.show(document.id).url,
            {
                version: params.version ?? version?.id,
                section: params.section,
            },
            {
                only: params.version ? undefined : ['section'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );

    const fileUrl = (page?: number | null) =>
        current
            ? documentRoutes.versions.file([document.id, current.id]).url +
              (page ? `#page=${page}` : '')
            : '#';

    return (
        <>
            <Head title={document.title} />

            <div className="flex flex-col gap-7">
                <PageHeader
                    title={document.title}
                    breadcrumb={
                        <div className="cc-caption flex flex-wrap items-center gap-2">
                            <Link
                                href={knowledge()}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {t('Knowledge base')}
                            </Link>
                            <span>/</span>
                            <Link
                                href={documentRoutes.index()}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {t('Documents')}
                            </Link>
                            <span>/</span>
                            <span className="font-medium text-cc-ink">
                                {document.title}
                            </span>
                        </div>
                    }
                    description={
                        <span className="flex flex-wrap items-center gap-3">
                            <DocumentTypeBadge
                                type={document.type}
                                isCore={document.isCore}
                            />
                            {current && (
                                <EntityChips
                                    target="document"
                                    facts={entityFacts}
                                    chips={entities}
                                    url={entityLinkRoutes.document.url([
                                        document.id,
                                        current.id,
                                    ])}
                                    canManage={canManage && entityAwareness}
                                    title={t('What is this document about?')}
                                />
                            )}
                            {current && (
                                <span>
                                    {current.filename}
                                    {current.createdAt &&
                                        ` · ${t('uploaded :date', { date: formatDate(current.createdAt) })}`}
                                </span>
                            )}
                        </span>
                    }
                    actions={
                        <>
                            {versions.length > 1 && (
                                <Select
                                    value={String(version?.id ?? '')}
                                    onValueChange={(value) =>
                                        visit({ version: Number(value) })
                                    }
                                >
                                    <SelectTrigger
                                        className="h-10 w-[300px]"
                                        aria-label={t('Version')}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {[...versions].reverse().map((item) => (
                                            <SelectItem
                                                key={item.id}
                                                value={String(item.id)}
                                            >
                                                {t('Version :number', {
                                                    number: item.number,
                                                })}
                                                {item.isCurrent
                                                    ? ` · ${t('live')}`
                                                    : item.status === 'review'
                                                      ? ` · ${t('ready for approval')}`
                                                      : item.status ===
                                                          'rejected'
                                                        ? ` · ${t('rejected')}`
                                                        : ''}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                            {canManage &&
                                !ignored &&
                                document.publishedVersion && (
                                    <Button
                                        variant="outline"
                                        className="h-10"
                                        onClick={() =>
                                            router.post(
                                                documentRoutes.ignore.url(
                                                    document.id,
                                                ),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <EyeOff />
                                        {t('Does not belong here')}
                                    </Button>
                                )}
                            {current && (
                                <Button
                                    variant="outline"
                                    className="h-10"
                                    asChild
                                >
                                    <a
                                        href={fileUrl()}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <ExternalLink />
                                        {t('Open original')}
                                    </a>
                                </Button>
                            )}
                        </>
                    }
                />

                {ignored && (
                    <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-2xl bg-cc-raised px-5 py-4">
                        <p className="min-w-0 flex-[1_1_320px] text-[14px] leading-[1.55]">
                            <strong className="font-bold">
                                {t('Ignored: this document counts nowhere.')}
                            </strong>{' '}
                            {[
                                ignored.by &&
                                    t(':name said it does not belong here.', {
                                        name: ignored.by,
                                    }),
                                ignored.at &&
                                    formatDate(ignored.at, {
                                        dateStyle: 'medium',
                                    }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                        {canManage && !correction && (
                            <Button
                                variant="outline"
                                className="h-11"
                                onClick={() =>
                                    router.delete(
                                        documentRoutes.restore.url(document.id),
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <Undo2 />
                                {t('Put back')}
                            </Button>
                        )}
                    </div>
                )}

                {correction && <CorrectionNotice correction={correction} />}

                {waiting && (
                    <section className="flex flex-col gap-3">
                        <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-2xl bg-cc-pending-bg px-5 py-4">
                            <p className="min-w-0 flex-[1_1_320px] text-[14px] leading-[1.55] text-cc-pending-fg">
                                <strong className="font-bold">
                                    {t('Waits for approval')}
                                </strong>
                                {waiting.subject &&
                                    `, ${t('together with the email “:subject”.', { subject: waiting.subject })}`}
                            </p>
                            <Button className="h-11" asChild>
                                <Link
                                    href={contributionRoutes.show(
                                        waiting.runId,
                                    )}
                                >
                                    {canManage ? t('Check') : t('Look at it')}
                                </Link>
                            </Button>
                        </div>
                        {waiting.misfit && (
                            <MisfitNotice
                                misfit={waiting.misfit}
                                conflicts={0}
                            />
                        )}
                    </section>
                )}

                <div className="flex flex-wrap items-end justify-between gap-3 border-b border-cc-border">
                    <div className="flex flex-wrap gap-1.5" role="tablist">
                        {(
                            [
                                [
                                    'structure',
                                    t('Document'),
                                    t(':count sections', {
                                        count: sections.length,
                                    }),
                                ] as const,
                                ['processing', t('Processing'), ''] as const,
                            ] as const
                        ).map(([item, label, meta]) => (
                            <button
                                key={item}
                                type="button"
                                role="tab"
                                aria-selected={tab === item}
                                onClick={() => setTab(item)}
                                className={cn(
                                    '-mb-px inline-flex h-11 cursor-pointer items-center gap-2 border-b-2 px-3.5 text-[14px] transition-colors',
                                    tab === item
                                        ? 'border-cc-ink font-bold text-cc-ink'
                                        : 'border-transparent font-medium text-cc-subtle hover:text-cc-ink',
                                )}
                            >
                                {label}
                                {meta && (
                                    <span className="text-[12px] font-medium text-cc-subtle">
                                        {meta}
                                    </span>
                                )}
                            </button>
                        ))}
                    </div>
                    {/* Only while it says something the page does not: how far
                        processing is, or that it failed. */}
                    {current && (processing || current.status === 'failed') && (
                        <StatusPipeline
                            status={current.status}
                            error={
                                document.version?.id === current.id
                                    ? document.version.error
                                    : null
                            }
                            className="mb-2 w-[220px]"
                        />
                    )}
                </div>

                {tab === 'processing' ? (
                    <div className="flex flex-col gap-3">
                        {runs.length === 0 && (
                            <p className="cc-panel cc-caption px-6 py-10 text-center">
                                {t('Processing has not started yet.')}
                            </p>
                        )}
                        {runs.map((run) => (
                            <RunCard
                                key={run.id}
                                run={run}
                                links={false}
                                open={run.id === runs[0].id}
                            />
                        ))}
                    </div>
                ) : sections.length === 0 ? (
                    <div className="cc-panel flex flex-col items-center gap-3 px-6 py-14 text-center">
                        <FileText className="size-7 text-cc-subtle" />
                        <p className="cc-caption max-w-[420px]">
                            {processing
                                ? t(
                                      'The structure appears here as soon as the document has been read.',
                                  )
                                : t('No sections were found in this version.')}
                        </p>
                    </div>
                ) : (
                    <div className="grid items-start gap-5 lg:grid-cols-[320px_minmax(0,1fr)]">
                        <div className="cc-panel overflow-hidden lg:sticky lg:top-24 lg:max-h-[calc(100vh-8rem)] lg:overflow-y-auto">
                            <div className="cc-label border-b border-cc-border px-4 py-2.5">
                                {t(':count sections', {
                                    count: sections.length,
                                })}
                            </div>
                            <SectionTree
                                sections={sections}
                                selectedId={section?.id ?? null}
                                onSelect={(id) => visit({ section: id })}
                                showChanges={(current?.number ?? 1) > 1}
                            />
                        </div>

                        {section && (
                            <div className="flex min-w-0 flex-col gap-5">
                                <div className="cc-panel flex flex-col gap-4 p-6">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="flex min-w-0 flex-col gap-1">
                                            <span className="cc-caption">
                                                {section.headingPath ||
                                                    t('Introduction')}
                                            </span>
                                            <h2 className="cc-subtitle">
                                                {section.heading ??
                                                    t('Introduction')}
                                            </h2>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {(current?.number ?? 1) > 1 && (
                                                <span className="rounded-md bg-cc-raised px-2 py-1 text-[12px] font-semibold text-cc-muted">
                                                    {t(
                                                        changeLabels[
                                                            section.change
                                                        ],
                                                    )}
                                                </span>
                                            )}
                                            {current?.isPdf &&
                                                section.pageFrom !== null && (
                                                    <Button
                                                        variant="outline"
                                                        className="h-9"
                                                        asChild
                                                    >
                                                        <a
                                                            href={fileUrl(
                                                                section.pageFrom,
                                                            )}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                        >
                                                            <ExternalLink />
                                                            {t('Page :page', {
                                                                page: section.pageFrom,
                                                            })}
                                                        </a>
                                                    </Button>
                                                )}
                                        </div>
                                    </div>

                                    {section.summary && (
                                        <div className="flex flex-col gap-1.5">
                                            <span className="cc-label">
                                                {t('Summary')}
                                            </span>
                                            <p className="cc-body">
                                                {section.summary}
                                            </p>
                                        </div>
                                    )}

                                    {section.topics.length > 0 && (
                                        <div className="flex flex-wrap items-center gap-2">
                                            <FolderOpen className="size-4 text-cc-subtle" />
                                            {section.topics.map((topic) => (
                                                <Link
                                                    key={topic.id}
                                                    href={topicRoutes.show(
                                                        topic.id,
                                                    )}
                                                    className="rounded-md bg-cc-raised px-2 py-1 text-[12px] font-semibold transition-colors hover:bg-cc-border"
                                                >
                                                    {topic.name}
                                                </Link>
                                            ))}
                                        </div>
                                    )}

                                    {section.facts.length > 0 && (
                                        <div className="flex flex-col gap-2">
                                            <span className="cc-label">
                                                {t('Facts')}
                                            </span>
                                            {section.facts.some(
                                                (fact) => fact.verdict,
                                            ) && (
                                                <p className="cc-caption">
                                                    {t(
                                                        'Waiting for approval. On approval a new fact is added, an already known one becomes one more source of the known fact, and an unchanged one carries on as it is.',
                                                    )}
                                                </p>
                                            )}
                                            <ul className="flex flex-col gap-2">
                                                {section.facts.map((fact) => (
                                                    <li
                                                        key={fact.id}
                                                        className="flex flex-wrap items-start gap-x-3 gap-y-2 rounded-lg bg-cc-bg px-3 py-2.5"
                                                    >
                                                        <span
                                                            className={cn(
                                                                'mt-0.5 shrink-0 rounded-md px-1.5 py-0.5 text-[11px] font-semibold',
                                                                fact.verdict
                                                                    ? verdictStyles[
                                                                          fact
                                                                              .verdict
                                                                      ]
                                                                    : factStatusStyles[
                                                                          fact
                                                                              .status
                                                                      ],
                                                            )}
                                                        >
                                                            {t(
                                                                fact.verdict
                                                                    ? verdictLabels[
                                                                          fact
                                                                              .verdict
                                                                      ]
                                                                    : factStatusLabels[
                                                                          fact
                                                                              .status
                                                                      ],
                                                            )}
                                                        </span>
                                                        <span
                                                            className={cn(
                                                                'cc-body min-w-[150px] flex-1 break-words',
                                                                fact.ignored &&
                                                                    'text-cc-muted',
                                                            )}
                                                        >
                                                            {fact.statement}
                                                        </span>
                                                        {fact.validFrom && (
                                                            <span className="cc-caption shrink-0">
                                                                {t(
                                                                    'from :date',
                                                                    {
                                                                        date: formatDate(
                                                                            fact.validFrom,
                                                                        ),
                                                                    },
                                                                )}
                                                            </span>
                                                        )}
                                                        <EntityChips
                                                            target="fact"
                                                            chips={
                                                                fact.entities
                                                            }
                                                            url={entityLinkRoutes.fact.url(
                                                                fact.id,
                                                            )}
                                                            canManage={
                                                                canManage &&
                                                                entityAwareness
                                                            }
                                                            title={t(
                                                                'What is this fact about?',
                                                            )}
                                                            compact
                                                        />
                                                        {canManage &&
                                                            (fact.status ===
                                                                'core' ||
                                                                fact.status ===
                                                                    'supplementary') && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        router.post(
                                                                            factRoutes.ignore.url(
                                                                                fact.id,
                                                                            ),
                                                                            {},
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        )
                                                                    }
                                                                    className="min-h-9 cursor-pointer text-[13px] font-semibold text-cc-subtle underline-offset-4 hover:text-cc-ink hover:underline"
                                                                >
                                                                    {t(
                                                                        'Does not belong here',
                                                                    )}
                                                                </button>
                                                            )}
                                                        {fact.ignored && (
                                                            <span className="cc-caption flex basis-full flex-wrap items-center gap-x-3">
                                                                {[
                                                                    fact.ignored
                                                                        .withDocument
                                                                        ? t(
                                                                              'Ignored with the document',
                                                                          )
                                                                        : fact
                                                                                .ignored
                                                                                .by
                                                                          ? t(
                                                                                ':name said it does not belong here.',
                                                                                {
                                                                                    name: fact
                                                                                        .ignored
                                                                                        .by,
                                                                                },
                                                                            )
                                                                          : null,
                                                                    fact.ignored
                                                                        .at &&
                                                                        formatDate(
                                                                            fact
                                                                                .ignored
                                                                                .at,
                                                                        ),
                                                                ]
                                                                    .filter(
                                                                        Boolean,
                                                                    )
                                                                    .join(
                                                                        ' · ',
                                                                    )}
                                                                {canManage &&
                                                                    !fact
                                                                        .ignored
                                                                        .withDocument && (
                                                                        <button
                                                                            type="button"
                                                                            onClick={() =>
                                                                                router.delete(
                                                                                    factRoutes.restore.url(
                                                                                        fact.id,
                                                                                    ),
                                                                                    {
                                                                                        preserveScroll: true,
                                                                                    },
                                                                                )
                                                                            }
                                                                            className="min-h-9 cursor-pointer font-semibold text-cc-ink underline underline-offset-4"
                                                                        >
                                                                            {t(
                                                                                'Put back',
                                                                            )}
                                                                        </button>
                                                                    )}
                                                            </span>
                                                        )}
                                                        {fact.known && (
                                                            <KnownFact
                                                                known={
                                                                    fact.known
                                                                }
                                                                conflict={
                                                                    fact.verdict ===
                                                                    'conflict'
                                                                }
                                                                explanation={
                                                                    fact.explanation
                                                                }
                                                            />
                                                        )}
                                                        <span className="basis-full">
                                                            <FactSources
                                                                sources={
                                                                    fact.sources
                                                                }
                                                                except={
                                                                    section.id
                                                                }
                                                                label={t(
                                                                    'Also in',
                                                                )}
                                                            />
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    )}
                                </div>

                                {section.chunks.length === 0 ? (
                                    <p className="cc-caption px-1">
                                        {t(
                                            'This section has no text of its own; its content is in its subsections.',
                                        )}
                                    </p>
                                ) : (
                                    section.chunks.map((chunk, index) => (
                                        <ChunkCard
                                            key={chunk.id}
                                            chunk={chunk}
                                            index={index}
                                        />
                                    ))
                                )}
                            </div>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * The fact the knowledge base already holds: where a repeated fact is known
 * from, or what a contradicted one says.
 */
function KnownFact({
    known,
    conflict,
    explanation,
}: {
    known: NonNullable<FactView['known']>;
    conflict: boolean;
    explanation: string | null;
}) {
    const t = useTranslations();
    const source =
        known.source.type === 'email' ? (
            <EmailSourceChip
                subject={known.source.title || t('(no subject)')}
                emailId={known.source.id}
            />
        ) : (
            <SourceChip
                documentId={known.source.id}
                title={known.source.title}
                versionNumber={known.source.versionNumber ?? undefined}
            />
        );

    if (!conflict) {
        return (
            <span className="flex basis-full flex-wrap items-center gap-1.5">
                <span className="cc-caption">{t('Known from')}</span>
                {source}
            </span>
        );
    }

    return (
        <span className="flex basis-full flex-col gap-1.5 border-l-2 border-cc-accent pl-3">
            <span className="cc-caption">{t('The knowledge base says')}</span>
            <span className="text-[13px] leading-[1.5] text-cc-muted">
                {known.statement}
            </span>
            {explanation && (
                <span className="text-[13px] leading-[1.5]">{explanation}</span>
            )}
            <span className="self-start">{source}</span>
        </span>
    );
}

/**
 * What it is about is being corrected: held against where it goes first, and
 * where something contradicts it, decided on the check page.
 */
function CorrectionNotice({
    correction,
}: {
    correction: { runId: number | null; waits: boolean; restore: boolean };
}) {
    const t = useTranslations();

    return (
        <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-2xl bg-cc-pending-bg px-5 py-4">
            <p className="min-w-0 flex-[1_1_320px] text-[14px] leading-[1.55] text-cc-pending-fg">
                {correction.restore
                    ? correction.waits
                        ? t(
                              'This is being put back. Something contradicts what is known now: decide on the check page.',
                          )
                        : t(
                              'This is being put back. Howy first holds it against what is known now.',
                          )
                    : correction.waits
                      ? t(
                            'What this is about is being corrected. Something contradicts it where it goes: decide on the check page.',
                        )
                      : t(
                            'What this is about is being corrected. Howy first holds it against what is known there.',
                        )}
            </p>
            {correction.waits && correction.runId !== null && (
                <Button className="h-11" asChild>
                    <Link href={contributionRoutes.show(correction.runId)}>
                        {t('Check')}
                    </Link>
                </Button>
            )}
        </div>
    );
}
