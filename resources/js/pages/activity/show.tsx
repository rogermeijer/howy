import { Head, Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { formatCost } from '@/components/admin/format';
import { PageHeader } from '@/components/cc/page-header';
import { RunCard } from '@/components/runs/run-card';
import { RunDetails } from '@/components/runs/run-details';
import { Button } from '@/components/ui/button';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useTranslations } from '@/hooks/use-translations';
import activity from '@/routes/activity';
import emailRoutes from '@/routes/emails';
import contributionRoutes from '@/routes/knowledge/contributions';
import documentRoutes from '@/routes/knowledge/documents';
import type { DetailedRun, LocalizationProps } from '@/types';

type Props = {
    currentId: number;
    root: DetailedRun;
    children: DetailedRun[];
    earlier: DetailedRun[];
    /** For super-admins only. */
    cost: { calls: number; tokens: number; costMicros: number } | null;
};

/**
 * One mail or upload and everything Howy did with it, down to the steps.
 */
export default function ActivityShow({
    currentId,
    root,
    children,
    earlier,
    cost,
}: Props) {
    const t = useTranslations();
    const { locale } = usePage<LocalizationProps>().props;

    useAccountUpdates('runs', ['root', 'children', 'earlier', 'cost']);

    const title =
        root.email?.subject ??
        root.document?.title ??
        root.title ??
        root.kindLabel;
    const current = children.filter((run) => run.isCurrent);
    const replaced = children.filter((run) => !run.isCurrent);
    const waits = root.status === 'action_required';
    // A document takes a dozen steps, a mail a handful.
    const opens = (run: DetailedRun) =>
        run.id === currentId || run.steps.length <= 5;

    return (
        <>
            <Head title={title} />

            <div className="flex flex-col gap-6">
                <PageHeader
                    title={title}
                    breadcrumb={
                        <div className="cc-caption flex items-center gap-2">
                            <Link
                                href={activity.index()}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {t('Activity')}
                            </Link>
                            <span>/</span>
                            <span className="truncate font-medium text-cc-ink">
                                {title}
                            </span>
                        </div>
                    }
                    description={
                        cost === null
                            ? undefined
                            : cost.calls > 0
                              ? t(
                                    'AI calls: :calls · tokens: :tokens · about :cost',
                                    {
                                        calls: cost.calls,
                                        tokens: cost.tokens.toLocaleString(
                                            locale,
                                        ),
                                        cost: formatCost(cost.costMicros),
                                    },
                                )
                              : t('No AI was used.')
                    }
                    actions={
                        <>
                            {waits && (
                                <Button className="h-10" asChild>
                                    <Link
                                        href={contributionRoutes.show(root.id)}
                                    >
                                        {t('Check')}
                                    </Link>
                                </Button>
                            )}
                            {root.email && (
                                <Button
                                    variant="outline"
                                    className="h-10"
                                    asChild
                                >
                                    <Link
                                        href={emailRoutes.show(root.email.id)}
                                    >
                                        {t('Open email')}
                                    </Link>
                                </Button>
                            )}
                            {root.document && (
                                <Button
                                    variant="outline"
                                    className="h-10"
                                    asChild
                                >
                                    <Link
                                        href={documentRoutes.show(
                                            root.document.id,
                                        )}
                                    >
                                        {t('Open document')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <section className="flex flex-col gap-3">
                    <RunCard run={root} open={opens(root)}>
                        <RunDetails details={root.details} />
                        <StepsNote run={root} />
                    </RunCard>
                    {current.map((run) => (
                        <RunCard
                            key={run.id}
                            run={run}
                            nested
                            open={opens(run)}
                        >
                            <RunDetails details={run.details} />
                            <StepsNote run={run} />
                        </RunCard>
                    ))}
                </section>

                {(replaced.length > 0 || earlier.length > 0) && (
                    <section className="flex flex-col gap-3">
                        <h2 className="cc-label">{t('Earlier runs')}</h2>
                        {[...replaced, ...earlier].map((run) => (
                            <RunCard key={run.id} run={run} links={false}>
                                <details className="group/past">
                                    <summary className="flex min-h-10 w-fit cursor-pointer list-none items-center gap-2 text-[13px] font-semibold text-cc-muted hover:text-cc-ink">
                                        {t('What came of it')}
                                        <ChevronDown className="size-4 transition-transform group-open/past:rotate-180" />
                                    </summary>
                                    <div className="pt-3">
                                        <RunDetails details={run.details} />
                                    </div>
                                </details>
                            </RunCard>
                        ))}
                    </section>
                )}
            </div>
        </>
    );
}

/** Moved here from before runs were kept: its result is known, its steps not. */
function StepsNote({ run }: { run: DetailedRun }) {
    const t = useTranslations();

    if (run.steps.length > 0 || run.status !== 'done') {
        return null;
    }

    return (
        <p className="cc-caption">
            {t('This run is from before steps and reasoning were kept.')}
        </p>
    );
}
