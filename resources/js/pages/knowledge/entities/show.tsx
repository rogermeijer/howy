import { Head, Link, router } from '@inertiajs/react';
import { MoreHorizontal, Plus, X } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Pager } from '@/components/admin/pager';
import { PageHeader } from '@/components/cc/page-header';
import {
    EntityFormDialog,
    IdentifierDialog,
    MergeDialog,
    RelationDialog,
} from '@/components/knowledge/entities/entity-dialogs';
import { CorrectLink } from '@/components/knowledge/entities/correct-link';
import { FindPanel } from '@/components/knowledge/entities/find-panel';
import { FactSources } from '@/components/knowledge/fact-sources';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import emailRoutes from '@/routes/emails';
import knowledgeRoutes from '@/routes/knowledge';
import documentRoutes from '@/routes/knowledge/documents';
import entityRoutes from '@/routes/knowledge/entities';
import entityLinkRoutes from '@/routes/knowledge/entity-links';
import linkRunRoutes from '@/routes/knowledge/link-runs';
import topicRoutes from '@/routes/knowledge/topics';
import type {
    EntityDetail,
    EntityFact,
    EntityFind,
    EntityIdentifier,
    EntityRelation,
    EntityRelationOption,
    Paginated,
} from '@/types';

type Props = {
    entity: EntityDetail;
    identifiers: EntityIdentifier[];
    identifierKinds: { value: string; label: string }[];
    externalRefs: {
        id: number;
        provider: string;
        externalId: string;
        url: string | null;
    }[];
    relations: EntityRelation[];
    relationOptions: EntityRelationOption[];
    facts: Paginated<EntityFact>;
    /** What shares its knowledge with it. */
    sharing: { id: number; name: string }[];
    /** Facts about those are on the page too. */
    related: boolean;
    find: EntityFind | null;
    documents: {
        linkId: number;
        id: number;
        title: string;
        ignored: boolean;
        facts: number;
    }[];
    threads: {
        linkId: number;
        id: number;
        subject: string | null;
        from: string | null;
        receivedAt: string | null;
    }[];
    folders: { linkId: number; id: number; name: string }[];
    canManage: boolean;
};

type Dialog = 'edit' | 'identifier' | 'relation' | 'merge' | null;

/** One client or project: what is known about it, and what it has to do with. */
export default function EntityPage({
    entity,
    identifiers,
    identifierKinds,
    externalRefs,
    relations,
    relationOptions,
    facts,
    sharing,
    related,
    find,
    documents,
    threads,
    folders,
    canManage,
}: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [dialog, setDialog] = useState<Dialog>(null);
    const close = (open: boolean) => !open && setDialog(null);

    const unlink = (linkId: number) =>
        router.delete(entityLinkRoutes.destroy.url(linkId), {
            preserveScroll: true,
        });

    return (
        <>
            <Head title={entity.name} />

            <div className="flex flex-col gap-6">
                <PageHeader
                    title={entity.name}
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
                                href={entityRoutes.index({
                                    query: { type: entity.type.id },
                                })}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {entity.type.name}
                            </Link>
                            <span>/</span>
                            <span className="font-medium text-cc-ink">
                                {entity.name}
                            </span>
                        </div>
                    }
                    description={
                        <span className="flex flex-wrap items-center gap-2">
                            {entity.archived && (
                                <span className="cc-tag cc-tag-noise">
                                    {t('Archived')}
                                </span>
                            )}
                            {entity.description && (
                                <span>{entity.description}</span>
                            )}
                        </span>
                    }
                    actions={
                        canManage && (
                            <>
                                <Button
                                    variant="outline"
                                    className="h-11 bg-cc-panel"
                                    onClick={() => setDialog('edit')}
                                >
                                    {t('Change')}
                                </Button>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            variant="outline"
                                            className="size-11 bg-cc-panel p-0"
                                            aria-label={t('Actions')}
                                        >
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem
                                            onSelect={() => setDialog('merge')}
                                        >
                                            {t('Merge into…')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                router.post(
                                                    entity.archived
                                                        ? entityRoutes.restore.url(
                                                              entity.id,
                                                          )
                                                        : entityRoutes.archive.url(
                                                              entity.id,
                                                          ),
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {entity.archived
                                                ? t('Put back from the archive')
                                                : t('Archive')}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </>
                        )
                    }
                />

                <AskForm entity={entity} />

                {canManage && !entity.archived && (
                    <FindPanel
                        find={find}
                        startUrl={linkRunRoutes.entity.url(entity.id)}
                        name={entity.name}
                        only={['find', 'facts', 'documents', 'threads']}
                    />
                )}

                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
                    <div className="flex min-w-0 flex-col gap-5">
                        {entity.summary && (
                            <Panel title={t('Overview')}>
                                <p className="text-[15px] leading-relaxed">
                                    {entity.summary}
                                </p>
                            </Panel>
                        )}

                        <Panel
                            title={t('Facts')}
                            count={facts.total}
                            action={
                                sharing.length > 0 && (
                                    <button
                                        type="button"
                                        aria-pressed={related}
                                        onClick={() =>
                                            router.get(
                                                entityRoutes.show.url(
                                                    entity.id,
                                                    {
                                                        query: related
                                                            ? undefined
                                                            : { related: 1 },
                                                    },
                                                ),
                                                {},
                                                {
                                                    preserveScroll: true,
                                                    preserveState: true,
                                                    replace: true,
                                                },
                                            )
                                        }
                                        className={cn(
                                            'min-h-10 max-w-full cursor-pointer rounded-full border-[1.5px] px-4 text-[13px] font-semibold',
                                            related
                                                ? 'border-cc-ink bg-cc-ink text-cc-bg'
                                                : 'border-cc-border-strong bg-cc-panel hover:border-cc-ink',
                                        )}
                                    >
                                        {sharing.length === 1
                                            ? t('Also about :name', {
                                                  name: sharing[0].name,
                                              })
                                            : t(
                                                  'Also about :count it belongs with',
                                                  { count: sharing.length },
                                              )}
                                    </button>
                                )
                            }
                        >
                            {facts.data.length === 0 ? (
                                <p className="cc-caption">
                                    {t('Nothing is linked to it yet.')}
                                </p>
                            ) : (
                                <ul className="flex flex-col gap-2">
                                    {facts.data.map((fact) => (
                                        <li
                                            key={fact.id}
                                            className="flex items-start gap-2 rounded-xl bg-cc-bg py-3 pr-2 pl-4"
                                        >
                                            <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                                                <span className="text-[15px] leading-[1.5] font-medium">
                                                    {fact.statement}
                                                </span>
                                                {fact.rule && (
                                                    <span className="text-[13px] leading-[1.5] text-cc-muted">
                                                        <span className="font-semibold text-cc-accent-deep">
                                                            {t('Exception to:')}
                                                        </span>{' '}
                                                        {fact.rule}
                                                    </span>
                                                )}
                                                <FactSources
                                                    sources={fact.sources}
                                                />
                                                {fact.also.length > 0 && (
                                                    <span className="cc-caption">
                                                        {fact.linkId === null
                                                            ? t('About')
                                                            : t(
                                                                  'Also about',
                                                              )}{' '}
                                                        {fact.also.map(
                                                            (item, index) => (
                                                                <span
                                                                    key={
                                                                        item.id
                                                                    }
                                                                >
                                                                    {index >
                                                                        0 &&
                                                                        ', '}
                                                                    <Link
                                                                        href={entityRoutes.show(
                                                                            item.id,
                                                                        )}
                                                                        className="font-semibold text-cc-ink hover:underline"
                                                                    >
                                                                        {
                                                                            item.name
                                                                        }
                                                                    </Link>
                                                                </span>
                                                            ),
                                                        )}
                                                    </span>
                                                )}
                                            </span>
                                            {canManage &&
                                                fact.linkId !== null && (
                                                    <CorrectLink
                                                        chip={{
                                                            linkId: fact.linkId,
                                                            id: entity.id,
                                                            name: entity.name,
                                                            type: entity.type
                                                                .name,
                                                        }}
                                                        target="fact"
                                                    />
                                                )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Pager page={facts} />
                        </Panel>

                        {threads.length > 0 && (
                            <Panel title={t('Threads')} count={threads.length}>
                                <ul className="flex flex-col">
                                    {threads.map((thread) => (
                                        <li
                                            key={thread.linkId}
                                            className="flex flex-wrap items-center justify-between gap-x-5 gap-y-1 border-t border-cc-border py-2 first:border-t-0"
                                        >
                                            <Link
                                                href={emailRoutes.show(
                                                    thread.id,
                                                )}
                                                className="min-w-0 flex-[1_1_240px] text-[15px] font-semibold hover:underline"
                                            >
                                                {thread.subject ||
                                                    t('(no subject)')}
                                            </Link>
                                            <span className="cc-caption">
                                                {[
                                                    thread.from,
                                                    thread.receivedAt &&
                                                        formatDate(
                                                            thread.receivedAt,
                                                        ),
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </span>
                                            {canManage && (
                                                <CorrectLink
                                                    chip={{
                                                        linkId: thread.linkId,
                                                        id: entity.id,
                                                        name: entity.name,
                                                        type: entity.type.name,
                                                    }}
                                                    target="thread"
                                                />
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}
                    </div>

                    <aside className="flex min-w-0 flex-col gap-5">
                        <Panel
                            title={t('How it is recognised')}
                            action={
                                canManage && (
                                    <AddButton
                                        onClick={() => setDialog('identifier')}
                                    />
                                )
                            }
                        >
                            {identifiers.length === 0 ? (
                                <p className="cc-caption">
                                    {t('By its name only.')}
                                </p>
                            ) : (
                                <ul className="flex flex-col gap-1">
                                    {identifiers.map((identifier) => (
                                        <li
                                            key={identifier.id}
                                            className="flex items-center justify-between gap-2"
                                        >
                                            <span className="flex min-w-0 flex-col">
                                                <span className="text-[14px] font-semibold break-words">
                                                    {identifier.value}
                                                </span>
                                                <span className="cc-caption">
                                                    {[
                                                        identifier.kindLabel,
                                                        identifier.addedBy,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            </span>
                                            {canManage && (
                                                <Remove
                                                    label={t('Remove :value', {
                                                        value: identifier.value,
                                                    })}
                                                    onRemove={() =>
                                                        router.delete(
                                                            entityRoutes.identifiers.destroy.url(
                                                                [
                                                                    entity.id,
                                                                    identifier.id,
                                                                ],
                                                            ),
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                />
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>

                        <Panel
                            title={t('Relations')}
                            action={
                                canManage &&
                                relationOptions.length > 0 && (
                                    <AddButton
                                        onClick={() => setDialog('relation')}
                                    />
                                )
                            }
                        >
                            {relations.length === 0 ? (
                                <p className="cc-caption">{t('None yet.')}</p>
                            ) : (
                                <ul className="flex flex-col gap-1">
                                    {relations.map((relation) => (
                                        <li
                                            key={`${relation.id}-${relation.entity.id}`}
                                            className="flex items-center justify-between gap-2 text-[14px]"
                                        >
                                            <span className="flex min-w-0 flex-col">
                                                <span>
                                                    {relation.label}{' '}
                                                    <Link
                                                        href={entityRoutes.show(
                                                            relation.entity.id,
                                                        )}
                                                        className="font-semibold hover:underline"
                                                    >
                                                        {relation.entity.name}
                                                    </Link>
                                                </span>
                                                {relation.sharesKnowledge && (
                                                    <span className="cc-caption">
                                                        {t('shares knowledge')}
                                                    </span>
                                                )}
                                            </span>
                                            {canManage && (
                                                <Remove
                                                    label={t('Remove :value', {
                                                        value: relation.entity
                                                            .name,
                                                    })}
                                                    onRemove={() =>
                                                        router.delete(
                                                            entityRoutes.relations.destroy.url(
                                                                [
                                                                    entity.id,
                                                                    relation.id,
                                                                ],
                                                            ),
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                />
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>

                        {documents.length > 0 && (
                            <Panel
                                title={t('Documents')}
                                count={documents.length}
                            >
                                <ul className="flex flex-col gap-1">
                                    {documents.map((item) => (
                                        <li
                                            key={item.linkId}
                                            className="flex items-center justify-between gap-2"
                                        >
                                            <span className="flex min-w-0 flex-wrap items-center gap-2">
                                                <Link
                                                    href={documentRoutes.show.url(
                                                        item.id,
                                                    )}
                                                    className={cn(
                                                        'min-w-0 text-[14px] font-semibold break-words hover:underline',
                                                        item.ignored &&
                                                            'text-cc-muted',
                                                    )}
                                                >
                                                    {item.title}
                                                </Link>
                                                {item.ignored && (
                                                    <span className="cc-tag cc-tag-noise">
                                                        {t('Ignored')}
                                                    </span>
                                                )}
                                            </span>
                                            {canManage && (
                                                <CorrectLink
                                                    chip={{
                                                        linkId: item.linkId,
                                                        id: entity.id,
                                                        name: entity.name,
                                                        type: entity.type.name,
                                                    }}
                                                    target="document"
                                                    facts={item.facts}
                                                />
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}

                        {folders.length > 0 && (
                            <Panel title={t('Folders')}>
                                <Linked
                                    items={folders.map((item) => ({
                                        linkId: item.linkId,
                                        label: item.name,
                                        href: topicRoutes.show.url(item.id),
                                    }))}
                                    name={entity.name}
                                    onRemove={canManage ? unlink : undefined}
                                />
                            </Panel>
                        )}

                        {externalRefs.length > 0 && (
                            <Panel title={t('In other systems')}>
                                <ul className="flex flex-col gap-1 text-[14px]">
                                    {externalRefs.map((ref) => (
                                        <li key={ref.id}>
                                            {ref.provider}:{' '}
                                            {ref.url ? (
                                                <a
                                                    href={ref.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-semibold underline underline-offset-4"
                                                >
                                                    {ref.externalId}
                                                </a>
                                            ) : (
                                                ref.externalId
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}
                    </aside>
                </div>
            </div>

            {dialog === 'edit' && (
                <EntityFormDialog open onOpenChange={close} entity={entity} />
            )}
            {dialog === 'identifier' && (
                <IdentifierDialog
                    open
                    onOpenChange={close}
                    entityId={entity.id}
                    kinds={identifierKinds}
                />
            )}
            {dialog === 'relation' && (
                <RelationDialog
                    open
                    onOpenChange={close}
                    entity={entity}
                    options={relationOptions}
                />
            )}
            {dialog === 'merge' && (
                <MergeDialog open onOpenChange={close} entity={entity} />
            )}
        </>
    );
}

function Panel({
    title,
    count,
    action,
    children,
}: {
    title: string;
    count?: number;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="cc-panel flex flex-col gap-3 p-5 sm:p-6">
            <div className="flex min-h-9 items-center justify-between gap-3">
                <h2 className="text-[16px] font-bold">
                    {title}
                    {count !== undefined && (
                        <span className="ml-2 font-medium text-cc-muted">
                            {count}
                        </span>
                    )}
                </h2>
                {action}
            </div>
            {children}
        </section>
    );
}

function AddButton({ onClick }: { onClick: () => void }) {
    const t = useTranslations();

    return (
        <Button
            variant="outline"
            className="h-10 bg-cc-panel"
            onClick={onClick}
        >
            <Plus />
            {t('Add')}
        </Button>
    );
}

function Remove({ label, onRemove }: { label: string; onRemove: () => void }) {
    return (
        <button
            type="button"
            aria-label={label}
            onClick={onRemove}
            className="inline-flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-full text-cc-subtle hover:bg-cc-raised hover:text-cc-ink"
        >
            <X className="size-4" />
        </button>
    );
}

function Linked({
    items,
    name,
    onRemove,
}: {
    items: { linkId: number; label: string; href: string }[];
    name: string;
    onRemove?: (linkId: number) => void;
}) {
    const t = useTranslations();

    return (
        <ul className="flex flex-col gap-1">
            {items.map((item) => (
                <li
                    key={item.linkId}
                    className="flex items-center justify-between gap-2"
                >
                    <Link
                        href={item.href}
                        className="min-w-0 text-[14px] font-semibold break-words hover:underline"
                    >
                        {item.label}
                    </Link>
                    {onRemove && (
                        <Remove
                            label={t('Not about :name', { name })}
                            onRemove={() => onRemove(item.linkId)}
                        />
                    )}
                </li>
            ))}
        </ul>
    );
}

/** A question about this one, answered from what is known of it first. */
function AskForm({ entity }: { entity: EntityDetail }) {
    const t = useTranslations();
    const [q, setQ] = useState('');

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();

                if (q.trim() !== '') {
                    router.get(
                        knowledgeRoutes.search.url({
                            query: { q, about: entity.id },
                        }),
                    );
                }
            }}
            className="flex flex-col gap-3 sm:flex-row"
        >
            <Input
                type="search"
                value={q}
                onChange={(event) => setQ(event.target.value)}
                aria-label={t('Search what is known about :name', {
                    name: entity.name,
                })}
                placeholder={t('Search what is known about :name', {
                    name: entity.name,
                })}
                className="h-12 shrink-0 bg-cc-panel sm:flex-1"
            />
            <Button type="submit" className="h-12 px-6">
                {t('Search')}
            </Button>
        </form>
    );
}
