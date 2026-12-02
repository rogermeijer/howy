import { Tag } from '@/components/cc/tag';
import { RunTag } from '@/components/runs/run-tag';
import { useTranslations } from '@/hooks/use-translations';
import type { InterpretationBrief } from '@/types';

/**
 * One tag that says where a mail stands: still being read, what came of it,
 * or why it was not read at all.
 */
export function InterpretationTag({
    interpretation,
    className,
}: {
    interpretation: InterpretationBrief | null;
    className?: string;
}) {
    const t = useTranslations();

    if (interpretation === null) {
        return (
            <Tag
                kind="noise"
                label={t('Not processed')}
                className={className}
            />
        );
    }

    const { status } = interpretation;

    if (status === 'skipped') {
        return (
            <Tag
                kind="noise"
                label={interpretation.statusLabel}
                className={className}
            />
        );
    }

    return <RunTag run={{ ...interpretation, status }} className={className} />;
}
