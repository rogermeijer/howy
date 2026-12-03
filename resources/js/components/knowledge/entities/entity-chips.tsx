import { Link, router } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import { CorrectLink } from '@/components/knowledge/entities/correct-link';
import type { CorrectTarget } from '@/components/knowledge/entities/correct-link';
import { EntityPicker } from '@/components/knowledge/entities/entity-picker';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import entityRoutes from '@/routes/knowledge/entities';
import entityLinkRoutes from '@/routes/knowledge/entity-links';
import type { EntityChip } from '@/types';

/**
 * What something is about, with, for administrators, a way to say so. Taking
 * one off knowledge or a mail asks what it is about then; a folder's is only
 * for finding one's way, and simply goes.
 */
export function EntityChips({
    chips,
    url,
    canManage,
    title,
    target,
    facts = {},
    compact = false,
}: {
    chips: EntityChip[];
    /** Where a new one is stored. */
    url: string;
    canManage: boolean;
    /** Asked when choosing one: "What is this about?" */
    title: string;
    target: CorrectTarget | 'folder';
    /** A document's facts per entity, which go along when that changes. */
    facts?: Record<number, number>;
    /** In a list: only a plus to add one. */
    compact?: boolean;
}) {
    const t = useTranslations();
    const [picking, setPicking] = useState(false);

    if (chips.length === 0 && !canManage) {
        return null;
    }

    return (
        <span className="inline-flex flex-wrap items-center gap-2">
            {chips.map((chip) => (
                <span
                    key={chip.linkId}
                    className="inline-flex min-h-9 items-center gap-1 rounded-full border-[1.5px] border-cc-border-strong bg-cc-panel pl-3 text-[13px] font-semibold text-cc-ink"
                >
                    <Link
                        href={entityRoutes.show(chip.id)}
                        className="inline-flex items-center gap-1.5 hover:underline"
                    >
                        {chip.name}
                        <span className="font-medium text-cc-muted">
                            {chip.type}
                        </span>
                    </Link>
                    {canManage && target !== 'folder' ? (
                        <CorrectLink
                            chip={chip}
                            target={target}
                            facts={facts[chip.id] ?? 0}
                        />
                    ) : canManage ? (
                        <button
                            type="button"
                            onClick={() =>
                                router.delete(
                                    entityLinkRoutes.destroy.url(chip.linkId),
                                    { preserveScroll: true },
                                )
                            }
                            aria-label={t('Not about :name', {
                                name: chip.name,
                            })}
                            className="inline-flex size-9 cursor-pointer items-center justify-center rounded-full text-cc-subtle hover:text-cc-ink"
                        >
                            <X className="size-3.5" />
                        </button>
                    ) : (
                        <span className="pr-2" />
                    )}
                </span>
            ))}
            {canManage && (
                <button
                    type="button"
                    onClick={() => setPicking(true)}
                    aria-label={compact ? title : undefined}
                    title={compact ? title : undefined}
                    className={cn(
                        'inline-flex cursor-pointer items-center justify-center gap-1.5 rounded-full border-[1.5px] border-cc-border-strong bg-cc-panel text-[13px] font-semibold text-cc-ink hover:border-cc-ink',
                        compact ? 'size-9' : 'min-h-9 px-3',
                    )}
                >
                    <Plus className="size-3.5" />
                    {!compact && t('Say what it is about')}
                </button>
            )}
            <EntityPicker
                open={picking}
                onOpenChange={setPicking}
                title={title}
                onPick={(entity) =>
                    router.post(
                        url,
                        { entity_id: entity.id },
                        {
                            preserveScroll: true,
                            onSuccess: () => setPicking(false),
                        },
                    )
                }
            />
        </span>
    );
}
