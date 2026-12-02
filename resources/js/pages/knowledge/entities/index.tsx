import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Pager } from '@/components/admin/pager';
import { WithHowy } from '@/components/brand/howy-name';
import { FindPanel } from '@/components/knowledge/entities/find-panel';
import { PageHeader } from '@/components/cc/page-header';
import { EntityFormDialog } from '@/components/knowledge/entities/entity-dialogs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import entityRoutes from '@/routes/knowledge/entities';
import linkRunRoutes from '@/routes/knowledge/link-runs';
import type { EntityFind, EntityListItem, Paginated } from '@/types';

type Props = {
    types: { id: number; name: string; count: number }[];
    typeId: number | null;
    entities: Paginated<EntityListItem>;
    q: string;
    archived: boolean;
    enabled: boolean;
    find: EntityFind | null;
    canManage: boolean;
};

/**
 * The clients, projects and whatever else the account keeps track of, one kind
 * at a time.
 */
export default function Entities({
    types,
    typeId,
    entities,
    q,
    archived,
    enabled,
    find,
    canManage,
}: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [search, setSearch] = useState(q);
    const [adding, setAdding] = useState(false);
    const type = types.find((item) => item.id === typeId);
    const title = type?.name ?? t('Clients and projects');

    const visit = (params: { type?: number; q?: string; archived?: boolean }) =>
        router.get(
            entityRoutes.index.url({
                query: {
                    type: params.type ?? typeId ?? undefined,
                    q: (params.q ?? search) || undefined,
                    archived: (params.archived ?? archived) ? 1 : undefined,
                },
            }),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <>
            <Head title={title} />

            <div className="flex flex-col gap-6">
                <PageHeader
                    title={title}
                    breadcrumb={
                        <div className="cc-caption flex items-center gap-2">
                            <Link
                                href={knowledge()}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {t('Knowledge base')}
                            </Link>
                            <span>/</span>
                            <span className="font-medium text-cc-ink">
                                {title}
                            </span>
                        </div>
                    }
                    description={
                        !enabled ? (
                            <WithHowy
                                text={t(
                                    'Howy recognises no new ones. Switch it on in Settings.',
                                )}
                            />
                        ) : undefined
                    }
                    actions={
                        canManage &&
                        types.length > 0 && (
                            <Button
                                className="h-11"
                                onClick={() => setAdding(true)}
                            >
                                <Plus strokeWidth={2.25} />
                                {t('Add')}
                            </Button>
                        )
                    }
                />

                <div
                    role="group"
                    aria-label={t('Kind')}
                    className="flex flex-wrap gap-2"
                >
                    {types.map((item) => (
                        <button
                            key={item.id}
                            type="button"
                            aria-pressed={item.id === typeId}
                            onClick={() => {
                                setSearch('');
                                visit({ type: item.id, q: '' });
                            }}
                            className={cn(
                                'min-h-11 cursor-pointer rounded-full border-[1.5px] px-4 text-[14px] font-semibold',
                                item.id === typeId
                                    ? 'border-cc-ink bg-cc-ink text-cc-bg'
                                    : 'border-cc-border-strong bg-cc-panel hover:border-cc-ink',
                            )}
                        >
                            {item.name}{' '}
                            <span className="font-medium">{item.count}</span>
                        </button>
                    ))}
                </div>

                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        visit({ q: search });
                    }}
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid flex-[1_1_280px] gap-2">
                        <Label htmlFor="entities-search">{t('Search')}</Label>
                        <Input
                            id="entities-search"
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={t('Name, other name or domain')}
                            className="h-11 bg-cc-panel"
                        />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        className="h-11 bg-cc-panel"
                    >
                        {t('Search')}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        aria-pressed={archived}
                        className="h-11 bg-cc-panel"
                        onClick={() => visit({ archived: !archived })}
                    >
                        {archived
                            ? t('Show what is active')
                            : t('Show the archive')}
                    </Button>
                </form>

                {canManage && type && type.count > 0 && !archived && (
                    <FindPanel
                        find={find}
                        startUrl={linkRunRoutes.type.url(type.id)}
                        name={type.name}
                        only={['find', 'entities']}
                    />
                )}

                {entities.data.length === 0 ? (
                    <div className="cc-panel flex flex-col items-start gap-3 px-6 py-8">
                        <p className="cc-caption max-w-prose">
                            {types.length === 0 ? (
                                t(
                                    'There are no kinds yet. Add one in Settings.',
                                )
                            ) : q !== '' || archived ? (
                                t('Nothing found.')
                            ) : (
                                <WithHowy
                                    text={t(
                                        'None yet. Add them here, and Howy recognises them from the first email on.',
                                    )}
                                />
                            )}
                        </p>
                    </div>
                ) : (
                    <ul className="cc-panel overflow-hidden">
                        {entities.data.map((entity) => (
                            <li
                                key={entity.id}
                                className="border-b border-cc-border last:border-b-0"
                            >
                                <Link
                                    href={entityRoutes.show(entity.id)}
                                    className="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 px-5 py-4 transition-colors hover:bg-cc-bg sm:px-6"
                                >
                                    <span className="flex min-w-0 flex-[1_1_300px] flex-col gap-0.5">
                                        <span className="text-[16px] font-bold break-words">
                                            {entity.name}
                                        </span>
                                        <span className="cc-caption">
                                            {[
                                                entity.aliases.length > 0
                                                    ? t('also: :names', {
                                                          names: entity.aliases.join(
                                                              ', ',
                                                          ),
                                                      })
                                                    : null,
                                                ...entity.relations,
                                                entity.description,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    </span>
                                    <span className="cc-caption">
                                        {[
                                            entity.factsCount === 1
                                                ? t('1 fact')
                                                : t(':count facts', {
                                                      count: entity.factsCount,
                                                  }),
                                            entity.documentsCount === 1
                                                ? t('1 document')
                                                : t(':count documents', {
                                                      count: entity.documentsCount,
                                                  }),
                                        ].join(', ')}
                                    </span>
                                    <span className="cc-caption">
                                        {entity.updatedAt &&
                                            formatDate(entity.updatedAt)}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                <Pager page={entities} />
            </div>

            {adding && (
                <EntityFormDialog
                    open
                    onOpenChange={setAdding}
                    types={types}
                    typeId={typeId}
                />
            )}
        </>
    );
}
