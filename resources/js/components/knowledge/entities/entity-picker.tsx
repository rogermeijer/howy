import { useEffect, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslations } from '@/hooks/use-translations';
import entityRoutes from '@/routes/knowledge/entities';
import type { EntityOption } from '@/types';

/**
 * Find a client, a project or whatever else the account keeps track of, by
 * name, another name, domain or code.
 */
export function EntityPicker({
    open,
    onOpenChange,
    title,
    description,
    typeId = null,
    exceptId = null,
    onPick,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    /** Only of this kind. */
    typeId?: number | null;
    exceptId?: number | null;
    onPick: (entity: EntityOption) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[500px]">
                <DialogTitle className="cc-subtitle">{title}</DialogTitle>
                <DialogDescription
                    className={description ? 'cc-caption' : 'sr-only'}
                >
                    {description ?? title}
                </DialogDescription>
                {/* Mounted with the dialog, so it starts over each time. */}
                <Results typeId={typeId} exceptId={exceptId} onPick={onPick} />
            </DialogContent>
        </Dialog>
    );
}

function Results({
    typeId,
    exceptId,
    onPick,
}: {
    typeId: number | null;
    exceptId: number | null;
    onPick: (entity: EntityOption) => void;
}) {
    const t = useTranslations();
    const [q, setQ] = useState('');
    const [found, setFound] = useState<EntityOption[] | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(
                entityRoutes.lookup.url({
                    query: {
                        q,
                        ...(typeId === null ? {} : { type: typeId }),
                        ...(exceptId === null ? {} : { except: exceptId }),
                    },
                }),
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller.signal,
                },
            )
                .then((response) => (response.ok ? response.json() : []))
                .then((data: EntityOption[]) => setFound(data))
                .catch(() => undefined);
        }, 200);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [q, typeId, exceptId]);

    return (
        <div className="flex flex-col gap-3">
            <div className="grid gap-2">
                <Label htmlFor="entity-search">{t('Search')}</Label>
                <Input
                    id="entity-search"
                    type="search"
                    value={q}
                    onChange={(event) => setQ(event.target.value)}
                    placeholder={t('Name, other name or domain')}
                    className="h-11"
                />
            </div>
            <ul className="flex max-h-[320px] flex-col gap-2 overflow-y-auto">
                {(found ?? []).map((entity) => (
                    <li key={entity.id}>
                        <button
                            type="button"
                            onClick={() => onPick(entity)}
                            className="flex min-h-11 w-full cursor-pointer flex-col justify-center rounded-xl border-[1.5px] border-cc-border-strong px-3 py-2 text-left hover:border-cc-ink"
                        >
                            <span className="text-[14px] font-semibold">
                                {entity.name}
                            </span>
                            <span className="cc-caption">
                                {[
                                    entity.type,
                                    entity.aliases.length > 0
                                        ? t('also: :names', {
                                              names: entity.aliases.join(', '),
                                          })
                                        : null,
                                    entity.archived ? t('archived') : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                        </button>
                    </li>
                ))}
                {found !== null && found.length === 0 && (
                    <li className="cc-caption px-3 py-2">
                        {t('Nothing found.')}
                    </li>
                )}
            </ul>
        </div>
    );
}
