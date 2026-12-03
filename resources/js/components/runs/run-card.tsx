import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowRightLeft,
    BookPlus,
    Link2,
    ChevronDown,
    MailOpen,
    MessageCircleQuestion,
    RotateCw,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { ProcessingTimeline } from '@/components/knowledge/processing-timeline';
import { RunTag } from '@/components/runs/run-tag';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import inboxRuns from '@/routes/inbox/runs';
import emailRoutes from '@/routes/emails';
import documentRoutes from '@/routes/knowledge/documents';
import type { Auth, RunKind, RunView } from '@/types';

const icons: Record<RunKind, typeof MailOpen> = {
    read: MailOpen,
    answer: MessageCircleQuestion,
    learn: BookPlus,
    link: Link2,
    correct: ArrowRightLeft,
};

export function RunIcon({
    kind,
    className,
}: {
    kind: RunKind;
    className?: string;
}) {
    const Icon = icons[kind];

    return <Icon className={className} strokeWidth={1.8} />;
}

/**
 * One run: what it does, where it stands, what it waits for, and behind a
 * click every step it took.
 */
export function RunCard({
    run,
    open = false,
    links = true,
    nested = false,
    children,
}: {
    run: RunView;
    open?: boolean;
    /** Link to the mail or document it works on. */
    links?: boolean;
    /** Set off by the run above it. */
    nested?: boolean;
    /** What it decided and what came of it, above its steps. */
    children?: ReactNode;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    const about = run.document
        ? `${run.document.title} · ${t('Version :number', { number: run.document.versionNumber })}`
        : run.email
          ? run.email.subject || t('(no subject)')
          : run.title;

    return (
        <article
            className={cn(
                'cc-panel flex flex-col gap-3 p-5',
                nested && 'sm:ml-8',
            )}
        >
            <div className="flex flex-wrap items-start gap-3">
                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-cc-raised text-cc-ink">
                    <RunIcon kind={run.kind} className="size-[18px]" />
                </div>
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="text-[15px] font-semibold">
                        {run.kindLabel}
                    </span>
                    {about &&
                        (links && run.document ? (
                            <Link
                                href={documentRoutes.show(run.document.id)}
                                className="truncate text-[14px] text-cc-muted hover:text-cc-ink hover:underline"
                            >
                                {about}
                            </Link>
                        ) : links && run.email ? (
                            <Link
                                href={emailRoutes.show(run.email.id)}
                                className="truncate text-[14px] text-cc-muted hover:text-cc-ink hover:underline"
                            >
                                {about}
                            </Link>
                        ) : (
                            <span className="truncate text-[14px] text-cc-muted">
                                {about}
                            </span>
                        ))}
                    <span className="cc-caption">
                        {[
                            run.triggerLabel,
                            run.triggeredBy,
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
                <RunTag run={run} />
            </div>

            {run.waitsFor && (
                <p className="text-[13px] text-cc-pending-fg">
                    {t('Waits for: :step', { step: run.waitsFor })}
                </p>
            )}
            {run.error && (
                <p className="text-[13px] text-cc-action-fg">{run.error}</p>
            )}

            {children}

            <div className="flex flex-wrap items-start justify-between gap-2">
                {run.steps.length > 0 && (
                    <details className="group min-w-0 flex-1" open={open}>
                        <summary className="flex min-h-10 cursor-pointer list-none items-center gap-2 text-[13px] font-semibold text-cc-muted hover:text-cc-ink">
                            {run.steps.length === 1
                                ? t('1 step')
                                : t(':count steps', {
                                      count: run.steps.length,
                                  })}
                            <ChevronDown className="size-4 transition-transform group-open:rotate-180" />
                        </summary>
                        <ProcessingTimeline steps={run.steps} />
                    </details>
                )}
                <RerunButton run={run} />
            </div>
        </article>
    );
}

/**
 * Run it again, as a new run. Reading a mail again can still send an answer
 * that did not go out before, so that is said first.
 */
export function RerunButton({ run }: { run: RunView }) {
    const t = useTranslations();
    const { auth } = usePage<{ auth: Auth }>().props;
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);

    if (!run.canRerun || !auth.isAccountAdmin) {
        return null;
    }

    const rerun = () =>
        router.post(
            inboxRuns.rerun.url(run.id),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    setAsking(false);
                },
            },
        );

    return (
        <>
            <Button
                variant="outline"
                className="h-10"
                disabled={busy}
                onClick={() =>
                    run.kind === 'learn' && run.document
                        ? rerun()
                        : setAsking(true)
                }
            >
                <RotateCw />
                {t('Run again')}
            </Button>
            <Dialog open={asking} onOpenChange={setAsking}>
                <DialogContent>
                    <DialogTitle>{t('Run this again?')}</DialogTitle>
                    <DialogDescription>
                        {t(
                            'This run stays as it is; a new one takes its place. A reply that already went out is not sent again, but one that did not go out before may go now.',
                        )}
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-10">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            className="h-10"
                            disabled={busy}
                            onClick={rerun}
                        >
                            {t('Run again')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
