import { usePage } from '@inertiajs/react';
import type { InterpretationKind } from '@/components/cc/tag';
import { Tag } from '@/components/cc/tag';
import { useTranslations } from '@/hooks/use-translations';
import type { Auth, RunOutcome, RunState } from '@/types';

const outcomeKinds: Record<RunOutcome, InterpretationKind> = {
    answered: 'question',
    not_found: 'pending',
    suggested: 'question',
    unsure: 'noise',
    added: 'knowledge',
    duplicate: 'noise',
    conflict: 'action',
    published: 'decision',
    rejected: 'noise',
    replaced: 'noise',
    linked: 'knowledge',
    corrected: 'knowledge',
    no_action: 'noise',
};

/**
 * Where a run stands: underway, waiting for someone, or what came of it. Only
 * an administrator can act on what waits; for everyone else it just waits.
 */
export function RunTag({
    run,
    className,
}: {
    run: RunState;
    className?: string;
}) {
    const t = useTranslations();
    const { auth } = usePage<{ auth: Auth }>().props;

    if (run.status === 'done' && run.outcome !== null) {
        return (
            <Tag
                kind={outcomeKinds[run.outcome]}
                label={run.outcomeLabel ?? run.statusLabel}
                className={className}
            />
        );
    }

    if (run.status === 'action_required') {
        return (
            <Tag
                kind="pending"
                label={
                    auth.isAccountAdmin
                        ? run.statusLabel
                        : t('Waiting for approval')
                }
                className={className}
            />
        );
    }

    return (
        <Tag
            kind={
                run.status === 'failed'
                    ? 'action'
                    : run.status === 'done' || run.status === 'cancelled'
                      ? 'noise'
                      : 'pending'
            }
            label={run.statusLabel}
            className={className}
        />
    );
}
