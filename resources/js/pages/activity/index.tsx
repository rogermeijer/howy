import { Head, Link, router } from '@inertiajs/react';
import { WithHowy } from '@/components/brand/howy-name';
import { Pager } from '@/components/admin/pager';
import { PageHeader } from '@/components/cc/page-header';
import { RunIcon } from '@/components/runs/run-card';
import { RunTag } from '@/components/runs/run-tag';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import activity from '@/routes/activity';
import type { Option, Paginated, RunRow } from '@/types';

type Filters = {
    status: string | null;
    kind: string | null;
    trigger: string | null;
    all: boolean;
};

type Props = {
    runs: Paginated<RunRow>;
    filters: Filters;
    options: { statuses: Option[]; kinds: Option[]; triggers: Option[] };
};

/**
 * Everything Howy does and did, whatever set it off: one row per mail or
 * upload, with the runs that followed.
 */
export default function Activity({ runs, filters, options }: Props) {
    const t = useTranslations();

    useAccountUpdates('runs', ['runs']);

    const filter = (changes: Partial<Filters>) => {
        const next = { ...filters, ...changes };

        router.get(
            activity.index.url({
                query: {
                    status: next.status ?? undefined,
                    kind: next.kind ?? undefined,
                    trigger: next.trigger ?? undefined,
                    all: next.all ? 1 : undefined,
                },
            }),
            {},
            { preserveState: true, preserveScroll: true },
        );
    };

    const choice = (
        label: string,
        value: string | null,
        items: Option[],
        every: string,
        onChange: (value: string | null) => void,
    ) => (
        <Select
            value={value ?? 'all'}
            onValueChange={(picked) =>
                onChange(picked === 'all' ? null : picked)
            }
        >
            <SelectTrigger
                aria-label={label}
                className="h-11 w-full bg-cc-panel sm:w-[200px]"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="all">{every}</SelectItem>
                {items.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <>
            <Head title={t('Activity')} />

            <div className="flex flex-col gap-6">
                <PageHeader
                    title={t('Activity')}
                    description={
                        <WithHowy
                            text={t(
                                'What Howy does with every email and document, where it stands and what waits for you.',
                            )}
                        />
                    }
                />

                <div className="flex flex-wrap items-center gap-2.5">
                    {choice(
                        t('Status'),
                        filters.status,
                        options.statuses,
                        t('Every status'),
                        (status) => filter({ status }),
                    )}
                    {choice(
                        t('Kind'),
                        filters.kind,
                        options.kinds,
                        t('Every kind'),
                        (kind) => filter({ kind }),
                    )}
                    {choice(
                        t('Trigger'),
                        filters.trigger,
                        options.triggers,
                        t('Every trigger'),
                        (trigger) => filter({ trigger }),
                    )}
                    <label className="flex min-h-11 cursor-pointer items-center gap-2.5 px-1 text-[14px] font-medium">
                        <Checkbox
                            checked={filters.all}
                            onCheckedChange={(checked) =>
                                filter({ all: checked === true })
                            }
                        />
                        {t('Also what led to nothing')}
                    </label>
                </div>

                {runs.data.length === 0 ? (
                    <div className="cc-panel cc-caption px-6 py-10 text-center">
                        {t('Nothing to show here yet.')}
                    </div>
                ) : (
                    <ul className="cc-panel overflow-hidden">
                        {runs.data.map((run) => (
                            <Row key={run.id} run={run} />
                        ))}
                    </ul>
                )}

                <Pager page={runs} />
            </div>
        </>
    );
}

function Row({ run }: { run: RunRow }) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    const title =
        run.email?.subject ?? run.document?.title ?? run.title ?? run.kindLabel;

    return (
        <li className="border-b border-cc-border last:border-b-0">
            <Link
                href={activity.show(run.id)}
                className="flex flex-col gap-2.5 px-6 py-4 transition-colors hover:bg-cc-bg"
            >
                <div className="flex flex-wrap items-center gap-3">
                    <RunIcon
                        kind={run.kind}
                        className="size-5 shrink-0 text-cc-ink"
                    />
                    <span className="min-w-0 flex-1 truncate text-[15px] font-semibold">
                        {title}
                    </span>
                    <RunTag run={run} />
                </div>
                <div className="cc-caption flex flex-wrap gap-x-3 gap-y-1 pl-8">
                    <span>
                        {[
                            run.triggerLabel,
                            run.email?.from,
                            run.createdAt &&
                                formatDate(run.createdAt, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                </div>
                {run.children.length > 0 && (
                    <ul className="flex flex-col gap-1.5 pl-8">
                        {run.children.map((child) => (
                            <li
                                key={child.id}
                                className="flex flex-wrap items-center gap-2 text-[13px] text-cc-muted"
                            >
                                <RunIcon
                                    kind={child.kind}
                                    className="size-4 shrink-0"
                                />
                                <span>
                                    {child.kindLabel}
                                    {child.title && ` · ${child.title}`}
                                </span>
                                <RunTag run={child} />
                            </li>
                        ))}
                    </ul>
                )}
                {run.error && (
                    <p className="pl-8 text-[13px] text-cc-action-fg">
                        {run.error}
                    </p>
                )}
                {run.waitsFor && (
                    <p className="pl-8 text-[13px] text-cc-pending-fg">
                        {t('Waits for: :step', { step: run.waitsFor })}
                    </p>
                )}
            </Link>
        </li>
    );
}
