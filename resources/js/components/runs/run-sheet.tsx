import { Link, router } from '@inertiajs/react';
import * as SheetPrimitive from '@radix-ui/react-dialog';
import { ChevronDown, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { formatCost } from '@/components/admin/format';
import { ProcessingTimeline } from '@/components/knowledge/processing-timeline';
import { RerunButton, RunIcon } from '@/components/runs/run-card';
import { RunDetails } from '@/components/runs/run-details';
import { RunTag } from '@/components/runs/run-tag';
import { Button } from '@/components/ui/button';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import emailRoutes from '@/routes/emails';
import contributionRoutes from '@/routes/knowledge/contributions';
import documentRoutes from '@/routes/knowledge/documents';
import type { DetailedRun, RunSheetData } from '@/types';

/**
 * The sheet over a timeline for one run: opening it puts `?run=` in the
 * address, so a link can open it too; what the timeline does not carry (the
 * times it ran before, and for super-admins the AI behind it) comes with that.
 */
export function useRunSheet(runs: DetailedRun[], sheet: RunSheetData | null) {
    const [openId, setOpenId] = useState<number | null>(sheet?.run.id ?? null);

    const visit = (id: number | null) => {
        const url = new URL(window.location.href);

        if (id === null) {
            url.searchParams.delete('run');
        } else {
            url.searchParams.set('run', String(id));
        }

        router.get(
            url.pathname + url.search,
            {},
            {
                only: ['sheet'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    const fromServer = sheet?.run.id === openId ? sheet : null;
    // What the timeline has is shown at once; the rest follows.
    const run = fromServer?.run ?? runs.find((item) => item.id === openId);

    return {
        open: (id: number) => {
            setOpenId(id);
            visit(id);
        },
        sheet: {
            open: openId !== null,
            run: run ?? null,
            earlier: fromServer?.earlier ?? null,
            cost: fromServer?.cost ?? null,
            onClose: () => {
                setOpenId(null);
                visit(null);
            },
        },
    };
}

export function RunSheet({
    open,
    run,
    earlier,
    cost,
    canReview,
    onClose,
}: {
    open: boolean;
    run: DetailedRun | null;
    /** Null while it is being fetched. */
    earlier: DetailedRun[] | null;
    cost: RunSheetData['cost'];
    canReview: boolean;
    onClose: () => void;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    // Kept while the sheet slides away.
    const shown = useRef<DetailedRun | null>(null);

    if (run !== null) {
        shown.current = run;
    }

    const current = run ?? shown.current;

    return (
        <SheetPrimitive.Root
            open={open && current !== null}
            onOpenChange={(next) => !next && onClose()}
        >
            <SheetPrimitive.Portal>
                <SheetPrimitive.Overlay className="cc-scrim fixed inset-0 z-50 bg-cc-ink/30" />
                <SheetPrimitive.Content className="cc-sheet fixed inset-y-0 right-0 z-50 flex w-full max-w-[560px] flex-col overflow-y-auto border-l border-cc-border bg-cc-panel shadow-[-16px_0_48px_rgba(13,27,30,0.18)] focus:outline-none">
                    {current && (
                        <div className="cc-sheet-body flex flex-col">
                            <div className="flex items-start gap-3 px-6 pt-6 pb-4">
                                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-cc-raised text-cc-ink">
                                    <RunIcon
                                        kind={current.kind}
                                        className="size-[18px]"
                                    />
                                </div>
                                <div className="flex min-w-0 flex-1 flex-col gap-1">
                                    <div className="flex flex-wrap items-center gap-2.5">
                                        <SheetPrimitive.Title className="text-[18px] font-bold tracking-[-0.02em]">
                                            {current.kindLabel}
                                        </SheetPrimitive.Title>
                                        <RunTag run={current} />
                                    </div>
                                    <SheetPrimitive.Description className="cc-caption">
                                        {[
                                            current.document?.title ??
                                                current.email?.subject ??
                                                current.title,
                                            current.triggerLabel,
                                            current.triggeredBy,
                                            current.createdAt &&
                                                formatDate(current.createdAt, {
                                                    dateStyle: 'medium',
                                                    timeStyle: 'short',
                                                }),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </SheetPrimitive.Description>
                                </div>
                                <SheetPrimitive.Close asChild>
                                    <Button
                                        variant="ghost"
                                        className="size-10 shrink-0 p-0"
                                        aria-label={t('Close')}
                                    >
                                        <X className="size-[18px]" />
                                    </Button>
                                </SheetPrimitive.Close>
                            </div>

                            <div className="flex flex-wrap gap-2 px-6 pb-5">
                                {current.waitsFor && (
                                    <Button className="h-10" asChild>
                                        <Link
                                            href={contributionRoutes.show(
                                                current.id,
                                            )}
                                        >
                                            {canReview
                                                ? t('Check')
                                                : t('Look at it')}
                                        </Link>
                                    </Button>
                                )}
                                {current.document && (
                                    <Button
                                        variant="outline"
                                        className="h-10"
                                        asChild
                                    >
                                        <Link
                                            href={documentRoutes.show(
                                                current.document.id,
                                            )}
                                        >
                                            {t('Open document')}
                                        </Link>
                                    </Button>
                                )}
                                {current.from && (
                                    <Button
                                        variant="outline"
                                        className="h-10"
                                        asChild
                                    >
                                        <Link
                                            href={emailRoutes.show(
                                                current.from.id,
                                            )}
                                        >
                                            {t('Open email')}
                                        </Link>
                                    </Button>
                                )}
                                <RerunButton run={current} />
                            </div>

                            {(current.waitsFor || current.error) && (
                                <div className="flex flex-col gap-1 border-t border-cc-border px-6 py-4 text-[13px]">
                                    {current.waitsFor && (
                                        <p className="text-cc-pending-fg">
                                            {t('Waits for: :step', {
                                                step: current.waitsFor,
                                            })}
                                        </p>
                                    )}
                                    {current.error && (
                                        <p className="text-cc-action-fg">
                                            {current.error}
                                        </p>
                                    )}
                                </div>
                            )}

                            {current.steps.length > 0 && (
                                <section className="flex flex-col gap-3 border-t border-cc-border px-6 py-5">
                                    <h3 className="cc-label">
                                        {current.steps.length === 1
                                            ? t('1 step')
                                            : t(':count steps', {
                                                  count: current.steps.length,
                                              })}
                                    </h3>
                                    <ProcessingTimeline steps={current.steps} />
                                </section>
                            )}

                            <section className="flex flex-col gap-3 border-t border-cc-border px-6 py-5">
                                <h3 className="cc-label">
                                    {t('What came of it')}
                                </h3>
                                <RunDetails details={current.details} />
                                {current.steps.length === 0 &&
                                    current.status === 'done' && (
                                        <p className="cc-caption">
                                            {t(
                                                'This run is from before steps and reasoning were kept.',
                                            )}
                                        </p>
                                    )}
                            </section>

                            {earlier !== null && earlier.length > 0 && (
                                <section className="flex flex-col gap-3 border-t border-cc-border px-6 py-5">
                                    <h3 className="cc-label">
                                        {t('Earlier runs')}
                                    </h3>
                                    {earlier.map((before) => (
                                        <details
                                            key={before.id}
                                            className="group/past rounded-[14px] border border-cc-border px-4"
                                        >
                                            <summary className="flex min-h-12 cursor-pointer list-none flex-wrap items-center gap-2.5 text-[13px] text-cc-muted hover:text-cc-ink">
                                                <RunTag run={before} />
                                                <span className="flex-1">
                                                    {before.createdAt &&
                                                        formatDate(
                                                            before.createdAt,
                                                            {
                                                                dateStyle:
                                                                    'medium',
                                                                timeStyle:
                                                                    'short',
                                                            },
                                                        )}
                                                </span>
                                                <ChevronDown className="size-4 transition-transform group-open/past:rotate-180" />
                                            </summary>
                                            <div className="pb-4">
                                                <RunDetails
                                                    details={before.details}
                                                />
                                            </div>
                                        </details>
                                    ))}
                                </section>
                            )}

                            {cost !== null && (
                                <section className="flex flex-col gap-1.5 border-t border-cc-border bg-cc-bg px-6 py-5">
                                    <h3 className="cc-label">
                                        {t('Only for super-admins')}
                                    </h3>
                                    <p className="cc-caption">
                                        {cost.calls > 0
                                            ? t(
                                                  'AI calls: :calls · tokens: :tokens · about :cost',
                                                  {
                                                      calls: cost.calls,
                                                      tokens: cost.tokens.toLocaleString(),
                                                      cost: formatCost(
                                                          cost.costMicros,
                                                      ),
                                                  },
                                              )
                                            : t('No AI was used.')}
                                    </p>
                                </section>
                            )}
                        </div>
                    )}
                </SheetPrimitive.Content>
            </SheetPrimitive.Portal>
        </SheetPrimitive.Root>
    );
}
