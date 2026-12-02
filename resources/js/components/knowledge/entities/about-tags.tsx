import { Link } from '@inertiajs/react';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import entityRoutes from '@/routes/knowledge/entities';

const shape =
    'inline-flex items-center rounded-full border-[1.5px] px-2.5 py-0.5 text-[12px] font-semibold';

/**
 * What something is about, to read: the clients or projects by name, or, where
 * that matters, the whole organisation.
 */
export function AboutTags({
    about,
    showCompany = false,
}: {
    about: { id: number; name: string }[];
    showCompany?: boolean;
}) {
    const t = useTranslations();

    if (about.length === 0) {
        return showCompany ? (
            <span className={cn(shape, 'border-cc-border text-cc-muted')}>
                {t('Whole organisation')}
            </span>
        ) : null;
    }

    return (
        <span className="inline-flex flex-wrap gap-1.5">
            {about.map((entity) =>
                // One that is yet to be added has no page.
                entity.id < 0 ? (
                    <span
                        key={entity.id}
                        className={cn(
                            shape,
                            'border-dashed border-cc-border-strong bg-cc-panel text-cc-ink',
                        )}
                    >
                        {entity.name}
                    </span>
                ) : (
                    <Link
                        key={entity.id}
                        href={entityRoutes.show(entity.id)}
                        className={cn(
                            shape,
                            'border-cc-border-strong bg-cc-panel text-cc-ink hover:border-cc-ink',
                        )}
                    >
                        {entity.name}
                    </Link>
                ),
            )}
        </span>
    );
}
