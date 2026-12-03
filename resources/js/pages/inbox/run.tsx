import { Head, Link } from '@inertiajs/react';
import { ArrowRight, ChevronDown, ChevronLeft, FileText } from 'lucide-react';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import type { TimelinePlace } from '@/components/mail/timeline';
import { TimelineItem, TimelineNode } from '@/components/mail/timeline';
import { RunCard } from '@/components/runs/run-card';
import { RunDetails } from '@/components/runs/run-details';
import { RunLine } from '@/components/runs/run-line';
import { RunSheet, useRunSheet } from '@/components/runs/run-sheet';
import { Button } from '@/components/ui/button';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { inbox } from '@/routes';
import contributionRoutes from '@/routes/knowledge/contributions';
import documentRoutes from '@/routes/knowledge/documents';
import type { DetailedRun, RunSheetData } from '@/types';

type Version = {
    id: number | null;
    documentId: number | null;
    title: string | null;
    filename: string | null;
    number: number | null;
    by: string | null;
    trigger: string;
    triggerLabel: string;
    at: string | null;
};

type Item =
    | { type: 'version'; key: string; version: Version }
    | { type: 'run'; key: string; run: DetailedRun };

type Props = {
    currentId: number;
    title: string;
    triggerLabel: string;
    people: string[];
    documentId: number | null;
    /** What it is about; nothing is the whole organisation. */
    about: { id: number | null; name: string; type: string }[];
    /** Where a correction moves it, while that is judged or waits. */
    moving: { from: string | null; to: string | null } | null;
    canReview: boolean;
    /** Oldest first. */
    items: Item[];
    earlier: DetailedRun[];
    sheet: RunSheetData | null;
};

/**
 * A conversation that is not a thread, as one line in time: a document with
 * each version and what Howy did with it, finding what is known about a
 * client or project, or a correction.
 */
export default function InboxRun({
    title,
    triggerLabel,
    people,
    documentId,
    about,
    moving,
    canReview,
    items,
    earlier,
    sheet,
}: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    useAccountUpdates('runs', ['items', 'earlier', 'about', 'moving', 'sheet']);

    const runs = items.flatMap((item) =>
        item.type === 'run' ? [item.run] : [],
    );
    const details = useRunSheet([...runs, ...earlier], sheet);
    const waiting = runs.find((run) => run.waitsFor !== null);

    const time = (value: string | null) =>
        value === null
            ? null
            : formatDate(value, {
                  dateStyle: undefined,
                  day: 'numeric',
                  month: 'short',
                  hour: 'numeric',
                  minute: '2-digit',
              });

    const placeOf = (index: number): TimelinePlace => ({
        first: index === 0,
        last: index === items.length - 1,
        gap: index === 0 ? 0 : items[index].type === 'version' ? 16 : 0,
    });

    return (
        <>
            <Head title={title} />

            <div className="flex flex-col gap-6">
                <div className="cc-caption flex items-center gap-2">
                    <Link
                        href={inbox()}
                        className="inline-flex items-center gap-1.5 text-cc-subtle transition-colors hover:text-cc-ink"
                    >
                        <ChevronLeft className="size-3.5" />
                        {t('Inbox')}
                    </Link>
                    <span>/</span>
                    <span className="truncate font-medium text-cc-ink">
                        {title}
                    </span>
                </div>

                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="flex min-w-0 flex-col gap-2">
                        <h1 className="text-[26px] leading-[1.2] font-semibold tracking-[-0.02em] break-words">
                            {title}
                        </h1>
                        <p className="cc-caption">
                            {[triggerLabel, ...people].join(' · ')}
                        </p>
                        <div className="flex flex-wrap items-center gap-2 text-[13px]">
                            <span className="font-semibold text-cc-muted">
                                {t('About')}
                            </span>
                            {moving ? (
                                <>
                                    <span className="inline-flex min-h-8 items-center gap-2 rounded-full border-[1.5px] border-dashed border-cc-pending-fg bg-cc-pending-bg px-3 font-semibold text-cc-pending-fg">
                                        <span className="line-through">
                                            {moving.from ??
                                                t('Whole organisation')}
                                        </span>
                                        <ArrowRight className="size-3.5" />
                                        {moving.to ?? t('Whole organisation')}
                                    </span>
                                    <span className="text-cc-muted">
                                        {t(
                                            'Until it is decided, it stays where it was.',
                                        )}
                                    </span>
                                </>
                            ) : (
                                <AboutTags
                                    about={about.map((chip) => ({
                                        // A whole kind has no page of its own.
                                        id: chip.id ?? -1,
                                        name:
                                            chip.id === null
                                                ? `${chip.name} · ${chip.type}`
                                                : chip.name,
                                    }))}
                                    showCompany
                                />
                            )}
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2.5">
                        {documentId !== null && (
                            <Button variant="outline" className="h-10" asChild>
                                <Link href={documentRoutes.show(documentId)}>
                                    {t('Open document')}
                                </Link>
                            </Button>
                        )}
                        {waiting && (
                            <Button className="h-10" asChild>
                                <Link
                                    href={contributionRoutes.show(waiting.id)}
                                >
                                    {canReview ? t('Check') : t('Look at it')}
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                <ol className="flex flex-col">
                    {items.map((item, index) =>
                        item.type === 'version' ? (
                            <TimelineItem
                                key={item.key}
                                place={placeOf(index)}
                                center={30}
                                node={
                                    <TimelineNode tone="quiet">
                                        <FileText className="size-[13px]" />
                                    </TimelineNode>
                                }
                            >
                                <article className="cc-panel flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-4">
                                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <span className="text-[15px] font-semibold">
                                            {item.version.by
                                                ? t(
                                                      ':name added version :number',
                                                      {
                                                          name: item.version.by,
                                                          number:
                                                              item.version
                                                                  .number ?? 1,
                                                      },
                                                  )
                                                : t('Version :number', {
                                                      number:
                                                          item.version.number ??
                                                          1,
                                                  })}
                                        </span>
                                        <span className="cc-caption truncate">
                                            {[
                                                item.version.filename,
                                                item.version.triggerLabel,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    </div>
                                    <span className="cc-caption">
                                        {time(item.version.at)}
                                    </span>
                                </article>
                            </TimelineItem>
                        ) : (
                            <RunLine
                                key={item.key}
                                run={item.run}
                                siblings={runs}
                                place={placeOf(index)}
                                time={time(
                                    item.run.startedAt ?? item.run.createdAt,
                                )}
                                canReview={canReview}
                                onDetails={(run) => details.open(run.id)}
                            />
                        ),
                    )}
                </ol>

                {earlier.length > 0 && (
                    <section className="flex flex-col gap-3">
                        <h2 className="cc-label">{t('Earlier runs')}</h2>
                        {earlier.map((run) => (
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

            <RunSheet {...details.sheet} canReview={canReview} />
        </>
    );
}
