import {
    EmailSourceChip,
    SourceChip,
} from '@/components/knowledge/source-chip';
import { useTranslations } from '@/hooks/use-translations';
import type { KnownFact } from '@/types';

/** Where a known fact comes from. */
export function KnownSource({ existing }: { existing: KnownFact }) {
    const t = useTranslations();

    return (
        <span className="flex flex-wrap items-center gap-1.5">
            {existing.source.type === 'email' ? (
                <EmailSourceChip
                    subject={existing.source.title || t('(no subject)')}
                    emailId={existing.source.id}
                />
            ) : (
                <SourceChip
                    documentId={existing.source.id}
                    title={existing.source.title}
                    versionNumber={existing.source.versionNumber ?? undefined}
                />
            )}
            {existing.status === 'proposed' && (
                <span className="cc-caption">
                    {t('also waiting for approval')}
                </span>
            )}
        </span>
    );
}
