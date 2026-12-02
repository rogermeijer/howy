import { Head, Link, usePage } from '@inertiajs/react';
import { formatCost } from '@/components/admin/format';
import { PageHeader } from '@/components/cc/page-header';
import { ReadingReasons } from '@/components/runs/reading-reasons';
import { RunCard } from '@/components/runs/run-card';
import { Button } from '@/components/ui/button';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useTranslations } from '@/hooks/use-translations';
import activity from '@/routes/activity';
import emailRoutes from '@/routes/emails';
import knowledgeRoutes from '@/routes/knowledge';
import documentRoutes from '@/routes/knowledge/documents';
import type { Interpretation, LocalizationProps, RunView } from '@/types';

type Props = {
    currentId: number;
    root: RunView;
    children: RunView[];
    earlier: RunView[];
    reading: Interpretation | null;
    cost: { calls: number; tokens: number; costMicros: number };
};

/**
 * One mail or upload and everything Howy did with it, down to the steps.
 */
export default function ActivityShow({
    currentId,
    root,
    children,
    earlier,
    reading,
    cost,
}: Props) {
    const t = useTranslations();
    const { locale } = usePage<LocalizationProps>().props;

    useAccountUpdates('runs', [
        'root',
        'children',
        'earlier',
        'reading',
        'cost',
    ]);

    const title =
        root.email?.subject ??
        root.document?.title ??
        root.title ??
        root.kindLabel;
    const current = children.filter((run) => run.isCurrent);
    const replaced = children.filter((run) => !run.isCurrent);
    const waits = root.status === 'action_required';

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
                        cost.calls > 0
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
                                    <Link href={knowledgeRoutes.approvals()}>
                                        {t('Go to approvals')}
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

                {reading && (
                    <section className="cc-panel flex flex-col gap-3 p-5">
                        <h2 className="cc-label">{t('How it was read')}</h2>
                        {reading.summary && (
                            <p className="text-[15px] leading-[1.55]">
                                {reading.summary}
                            </p>
                        )}
                        <ReadingReasons reading={reading} />
                    </section>
                )}

                <section className="flex flex-col gap-3">
                    <RunCard run={root} open={root.id === currentId} />
                    {current.map((run) => (
                        <RunCard
                            key={run.id}
                            run={run}
                            nested
                            open={run.id === currentId}
                        />
                    ))}
                </section>

                {(replaced.length > 0 || earlier.length > 0) && (
                    <section className="flex flex-col gap-3">
                        <h2 className="cc-label">{t('Earlier runs')}</h2>
                        {[...replaced, ...earlier].map((run) => (
                            <RunCard key={run.id} run={run} links={false} />
                        ))}
                    </section>
                )}
            </div>
        </>
    );
}
