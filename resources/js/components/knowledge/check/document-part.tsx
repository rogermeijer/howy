import { Link } from '@inertiajs/react';
import { ChevronDown, FolderOpen, Link2, Upload } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { ClaimRow } from '@/components/knowledge/check/claim-row';
import { KnownSource } from '@/components/knowledge/check/known-source';
import { FactSources } from '@/components/knowledge/fact-sources';
import { useKeptOut } from '@/components/mail/kept-out';
import { EmailSourceChip } from '@/components/knowledge/source-chip';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import documentRoutes from '@/routes/knowledge/documents';
import topicRoutes from '@/routes/knowledge/topics';
import type {
    ContributionDocument,
    ContributionGroup,
    ExpiringFact,
} from '@/types';

type Choose = (key: string, choice: 'add' | 'omit' | null) => void;

/**
 * What one document would add, section by section, and what changes quietly
 * when it is approved.
 */
export function DocumentPart({
    document,
    canManage,
    busy,
    onChoose,
}: {
    document: ContributionDocument;
    canManage: boolean;
    busy: boolean;
    onChoose: Choose;
}) {
    const t = useTranslations();
    const keptOut = useKeptOut();
    const suggestedOut = document.suggestion === 'omit';

    return (
        <section className="cc-panel flex flex-col gap-4 p-5 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <h3
                        className={cn(
                            'text-[17px] font-bold break-words',
                            document.leftOut && 'text-cc-muted line-through',
                        )}
                    >
                        <Link
                            href={documentRoutes.show(document.documentId, {
                                query: { version: document.versionId },
                            })}
                            className="hover:underline"
                        >
                            {document.title}
                        </Link>
                    </h3>
                    <span className="cc-caption">
                        {document.replaces !== null
                            ? t('Version :number, replaces version :replaces', {
                                  number: document.versionNumber,
                                  replaces: document.replaces,
                              })
                            : t('New document')}
                        {' · '}
                        {t(':count facts', { count: document.factsCount })}
                    </span>
                    {document.turnedDown && (
                        <span className="text-[13px] font-semibold text-cc-pending-fg">
                            {keptOut({ ...document.turnedDown, reason: null })}
                        </span>
                    )}
                    <AboutTags about={document.about} />
                </div>
                {canManage && !document.forced && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() =>
                            onChoose(
                                `d${document.versionId}`,
                                document.leftOut
                                    ? suggestedOut
                                        ? 'add'
                                        : null
                                    : suggestedOut
                                      ? null
                                      : 'omit',
                            )
                        }
                        className={cn(
                            'min-h-11 cursor-pointer rounded-full border-[1.5px] px-4 text-[13px] font-semibold disabled:cursor-default',
                            document.leftOut && suggestedOut
                                ? 'border-cc-accent-deep bg-cc-accent-tint text-cc-accent-deep'
                                : 'border-cc-border-strong bg-cc-panel hover:border-cc-ink',
                        )}
                    >
                        {document.leftOut
                            ? suggestedOut
                                ? t('Take in anyway')
                                : t('Put the document back')
                            : t('Leave out the document')}
                    </button>
                )}
            </div>

            {document.error && (
                <p className="rounded-xl bg-cc-action-bg px-4 py-3 text-[14px] leading-[1.55] text-cc-action-fg">
                    {document.error}
                </p>
            )}

            {document.leftOut ? (
                <p className="rounded-xl bg-cc-action-bg px-4 py-3 text-[14px] leading-[1.55] text-cc-action-fg">
                    {document.forced
                        ? document.reason
                        : t(
                              'The whole document stays out. On approval its file is removed. It is only looked at again when someone sends it to Howy or asks for it. What the email says itself stays.',
                          )}
                </p>
            ) : (
                <>
                    {document.groups.length === 0 && (
                        <p className="cc-caption">
                            {t(
                                'It adds no facts of its own. Its text is found once approved.',
                            )}
                        </p>
                    )}
                    {document.groups.map((group) => (
                        <SectionGroup
                            key={group.sectionId}
                            group={group}
                            versionId={document.versionId}
                            canManage={canManage}
                            busy={busy}
                            onChoose={onChoose}
                        />
                    ))}
                    {document.groups.length > 0 && canManage && (
                        <p className="cc-caption">
                            {t(
                                'Leave out one fact and the text it stands in can still be found. Leave out a section and its text is not found either.',
                            )}
                        </p>
                    )}
                    <Quietly document={document} />
                </>
            )}
        </section>
    );
}

function SectionGroup({
    group,
    versionId,
    canManage,
    busy,
    onChoose,
}: {
    group: ContributionGroup;
    versionId: number;
    canManage: boolean;
    busy: boolean;
    onChoose: Choose;
}) {
    const t = useTranslations();
    // What is left out is there to look at, but not in the way.
    const [open, setOpen] = useState(!group.leftOut);
    const suggestedOut = group.suggestion === 'omit';
    const inside = group.facts.filter((fact) => !fact.leftOut).length;

    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={() => setOpen((current) => !current)}
                    className="inline-flex min-h-11 min-w-0 cursor-pointer items-center gap-2 text-left text-[15px] font-semibold"
                >
                    <ChevronDown
                        className={cn(
                            'size-4 shrink-0 transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                    <span
                        className={cn(
                            group.leftOut && 'text-cc-muted line-through',
                        )}
                    >
                        {group.heading.split(' › ').at(-1) ||
                            t('(introduction)')}
                    </span>
                    <span className="font-medium text-cc-muted">
                        {group.leftOut
                            ? t('stays out')
                            : inside === group.facts.length
                              ? t(':count facts', { count: inside })
                              : t(':count of :total facts', {
                                    count: inside,
                                    total: group.facts.length,
                                })}
                    </span>
                </button>
                {canManage && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() =>
                            onChoose(
                                group.key,
                                group.leftOut
                                    ? suggestedOut
                                        ? 'add'
                                        : null
                                    : suggestedOut
                                      ? null
                                      : 'omit',
                            )
                        }
                        className={cn(
                            'min-h-11 cursor-pointer rounded-full border-[1.5px] px-4 text-[13px] font-semibold disabled:cursor-default',
                            group.leftOut && suggestedOut
                                ? 'border-cc-accent-deep bg-cc-accent-tint text-cc-accent-deep'
                                : 'border-cc-border-strong bg-cc-panel hover:border-cc-ink',
                        )}
                    >
                        {group.leftOut
                            ? suggestedOut
                                ? t('Take in anyway')
                                : t('Put back')
                            : t('Leave out section')}
                    </button>
                )}
            </div>
            {group.leftOut && group.reason && (
                <p className="text-[13px] leading-[1.5] text-cc-accent-deep">
                    {t('Howy leaves this out: :reason', {
                        reason: group.reason,
                    })}
                </p>
            )}
            {open && group.facts.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {group.facts.map((fact) => (
                        <ClaimRow
                            key={fact.key}
                            claim={fact}
                            versionId={versionId}
                            canManage={canManage}
                            busy={busy}
                            onChoose={(choice) => onChoose(fact.key, choice)}
                        />
                    ))}
                </ul>
            )}
        </div>
    );
}

/** What approving changes without anyone having to decide. */
function Quietly({ document }: { document: ContributionDocument }) {
    const t = useTranslations();
    const differences = (
        [
            ['changed', ':count changed'],
            ['added', ':count added'],
            ['removed', ':count removed'],
        ] as const
    )
        .filter(([key]) => document.sections[key] > 0)
        .map(([key, label]) => t(label, { count: document.sections[key] }));

    return (
        <div className="flex flex-col gap-2">
            {document.expiring.length > 0 && (
                <Folded
                    open
                    title={t('Expires on approval (:count)', {
                        count: document.expiring.length,
                    })}
                    caption={t(
                        'Facts of the previous version that no longer hold once this version is approved. They are kept as history.',
                    )}
                >
                    <ExpiringFacts
                        facts={document.expiring}
                        documentId={document.documentId}
                        previousVersionId={document.previousVersionId}
                    />
                </Folded>
            )}
            {document.known.length > 0 && (
                <Folded
                    title={t('Already known (:count)', {
                        count: document.known.length,
                    })}
                    caption={t(
                        'This document becomes one more source of them. Nothing is added twice, and nothing needs doing here.',
                    )}
                >
                    <ul className="flex flex-col gap-1.5">
                        {document.known.map((fact) => (
                            <li
                                key={fact.id}
                                className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg bg-cc-bg px-3 py-2 text-[14px]"
                            >
                                <span>{fact.statement}</span>
                                {fact.existing && (
                                    <KnownSource existing={fact.existing} />
                                )}
                            </li>
                        ))}
                    </ul>
                </Folded>
            )}
            {document.carried.length > 0 && (
                <Folded
                    title={t('Carried over unchanged (:count)', {
                        count: document.carried.length,
                    })}
                    caption={t(
                        'A changed section says these word for word as before: they carry on as they are.',
                    )}
                >
                    <ul className="flex flex-col gap-1.5">
                        {document.carried.map((fact) => (
                            <li
                                key={fact.id}
                                className="rounded-lg bg-cc-bg px-3 py-2 text-[14px] leading-[1.5]"
                            >
                                {fact.statement}
                            </li>
                        ))}
                    </ul>
                </Folded>
            )}
            {document.staying.length > 0 && (
                <Folded
                    title={t('Stays, stated elsewhere too (:count)', {
                        count: document.staying.length,
                    })}
                    caption={t(
                        'Not in this version any more, but another document or a mail states it too: the fact keeps counting, cited from there.',
                    )}
                >
                    <ul className="flex flex-col gap-1.5">
                        {document.staying.map((fact) => (
                            <li
                                key={fact.id}
                                className="flex flex-col gap-1.5 rounded-lg bg-cc-bg px-3 py-2 text-[14px] leading-[1.5]"
                            >
                                {fact.statement}
                                <FactSources sources={[fact.source]} />
                            </li>
                        ))}
                    </ul>
                </Folded>
            )}
            <Folded
                title={t('Where it came from')}
                caption={
                    document.firstVersion
                        ? document.filename
                        : [
                              document.replaces !== null
                                  ? t(
                                        'Sections compared with version :version:',
                                        {
                                            version: document.replaces,
                                        },
                                    )
                                  : t(
                                        'Sections compared with the previous version:',
                                    ),
                              differences.length > 0
                                  ? differences.join(' · ')
                                  : t('none changed'),
                          ].join(' ')
                }
            >
                <Origin document={document} />
            </Folded>
        </div>
    );
}

/** A quiet row that opens on demand. */
function Folded({
    title,
    caption,
    open = false,
    children,
}: {
    title: string;
    caption: string;
    open?: boolean;
    children: ReactNode;
}) {
    return (
        <details
            open={open}
            className="group rounded-xl border border-cc-border px-4 py-3"
        >
            <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3">
                <span className="flex min-w-0 flex-col gap-0.5">
                    <span className="text-[14px] font-semibold">{title}</span>
                    <span className="cc-caption">{caption}</span>
                </span>
                <ChevronDown className="size-4 shrink-0 transition-transform group-open:rotate-180" />
            </summary>
            <div className="mt-3">{children}</div>
        </details>
    );
}

/** Where the version came from, where it was placed and where it will be filed. */
function Origin({ document }: { document: ContributionDocument }) {
    const t = useTranslations();
    const placement = document.placement;

    return (
        <div className="flex flex-col gap-3">
            <ul className="flex flex-col gap-2">
                {document.sources.map((source, index) => (
                    <li key={index} className="flex flex-col gap-1">
                        {source.kind === 'mail' ? (
                            <EmailSourceChip
                                subject={source.subject || t('(no subject)')}
                                emailId={source.emailId}
                            />
                        ) : (
                            <span className="inline-flex items-center gap-1.5 text-[13px] font-medium">
                                <Upload className="size-3.5 text-cc-subtle" />
                                {source.user
                                    ? t('Uploaded by :name', {
                                          name: source.user,
                                      })
                                    : t('Uploaded')}
                            </span>
                        )}
                        <span className="cc-caption">
                            {[source.from, source.filename]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    </li>
                ))}
            </ul>

            {placement && placement.kind !== 'new' && placement.title && (
                <p className="flex items-start gap-2 text-[13px]">
                    <Link2 className="mt-0.5 size-4 shrink-0 text-cc-subtle" />
                    <span>
                        {placement.kind === 'version'
                            ? t('Recognised as the next version of')
                            : placement.kind === 'same_content'
                              ? t('The same text as')
                              : t('This looks like a new version of')}{' '}
                        {placement.document_id ? (
                            <Link
                                href={documentRoutes.show(
                                    placement.document_id,
                                )}
                                className="font-semibold underline underline-offset-[3px]"
                            >
                                {placement.title}
                            </Link>
                        ) : (
                            <span className="font-semibold">
                                {placement.title}
                            </span>
                        )}
                        {placement.reason && (
                            <span className="text-cc-muted">
                                {' '}
                                · {placement.reason}
                            </span>
                        )}
                        {placement.kind === 'similar' && (
                            <span className="text-cc-muted">
                                {' '}
                                ·{' '}
                                {t(
                                    'To keep its history together, upload it there as a new version instead.',
                                )}
                            </span>
                        )}
                    </span>
                </p>
            )}

            {document.error && (
                <p className="rounded-lg bg-cc-action-bg px-3 py-2 text-[13px] text-cc-action-fg">
                    {document.error}
                </p>
            )}

            {document.folders.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                    <FolderOpen className="size-4 text-cc-subtle" />
                    <span className="cc-caption">{t('Filed under')}</span>
                    {document.folders.map((folder) => (
                        <Link
                            key={folder.id}
                            href={topicRoutes.show(folder.id)}
                            className="rounded-md bg-cc-raised px-2 py-1 text-[12px] font-semibold transition-colors hover:bg-cc-border"
                        >
                            {folder.name}
                            {folder.isNew && (
                                <span className="ml-1.5 text-cc-accent-deep">
                                    {t('new')}
                                </span>
                            )}
                        </Link>
                    ))}
                </div>
            )}

            {document.summary && (
                <details className="group">
                    <summary className="cc-caption cursor-pointer list-none font-semibold hover:text-cc-ink">
                        {t('Summary')}
                    </summary>
                    <p className="mt-2 text-[13px] leading-[1.6]">
                        {document.summary}
                    </p>
                </details>
            )}
        </div>
    );
}

/**
 * The facts of the previous version that no longer hold, under the section
 * they came from: gone from the document, or changed, with the new fact
 * that takes their place.
 */
function ExpiringFacts({
    facts,
    documentId,
    previousVersionId,
}: {
    facts: ExpiringFact[];
    documentId: number;
    previousVersionId: number | null;
}) {
    const t = useTranslations();

    return (
        <div className="flex flex-col gap-3">
            {bySection(facts).map((group) => (
                <div key={group.facts[0].id} className="flex flex-col gap-1.5">
                    <span className="flex flex-wrap items-center gap-2">
                        {group.sectionId !== null &&
                        previousVersionId !== null ? (
                            <Link
                                href={documentRoutes.show(documentId, {
                                    query: {
                                        version: previousVersionId,
                                        section: group.sectionId,
                                    },
                                })}
                                className="text-[12px] font-bold text-cc-muted hover:text-cc-ink hover:underline"
                            >
                                § {group.heading?.split(' › ').at(-1)}
                            </Link>
                        ) : (
                            <span className="text-[12px] font-bold text-cc-muted">
                                § {group.heading?.split(' › ').at(-1)}
                            </span>
                        )}
                        <span
                            className={cn(
                                'rounded-md px-1.5 py-0.5 text-[11px] font-semibold',
                                group.facts[0].sectionRemoved
                                    ? 'bg-cc-action-bg text-cc-action-fg'
                                    : 'bg-cc-pending-bg text-cc-pending-fg',
                            )}
                        >
                            {group.facts[0].sectionRemoved
                                ? t('Section removed')
                                : t('Section changed')}
                        </span>
                    </span>
                    <ul className="flex flex-col gap-1.5">
                        {group.facts.map((fact) => (
                            <li
                                key={fact.id}
                                className="grid gap-2 rounded-xl bg-cc-bg p-3 sm:grid-cols-2"
                            >
                                <span className="text-[14px] leading-[1.5] text-cc-muted line-through decoration-cc-faint">
                                    {fact.statement}
                                </span>
                                {fact.replacedBy && (
                                    <span className="text-[14px] leading-[1.5]">
                                        <span className="text-cc-subtle">
                                            {t('Becomes')}:
                                        </span>{' '}
                                        {fact.replacedBy}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

/** Facts in document order, grouped where they share a section. */
function bySection<
    T extends { sectionId: number | null; heading: string | null },
>(
    facts: T[],
): { sectionId: number | null; heading: string | null; facts: T[] }[] {
    const groups: {
        sectionId: number | null;
        heading: string | null;
        facts: T[];
    }[] = [];

    for (const fact of facts) {
        const last = groups.at(-1);

        if (last && last.sectionId === fact.sectionId) {
            last.facts.push(fact);
        } else {
            groups.push({
                sectionId: fact.sectionId,
                heading: fact.heading,
                facts: [fact],
            });
        }
    }

    return groups;
}
