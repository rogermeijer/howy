import { Head, Link } from '@inertiajs/react';
import {
    ArrowDownUp,
    ChevronLeft,
    FileX,
    MessageSquareMore,
    Minus,
    ThumbsUp,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { WithHowy } from '@/components/brand/howy-name';
import { EntityChips } from '@/components/knowledge/entities/entity-chips';
import { EmailSourceChip } from '@/components/knowledge/source-chip';
import { ProcessAnyway, useKeptOut } from '@/components/mail/kept-out';
import { messageAnchor, ThreadMessage } from '@/components/mail/thread-message';
import type { TimelinePlace } from '@/components/mail/timeline';
import {
    TimelineDot,
    TimelineItem,
    TimelineNode,
} from '@/components/mail/timeline';
import { UnplacedChips } from '@/components/runs/run-claims';
import { RunLine } from '@/components/runs/run-line';
import { RunSheet, useRunSheet } from '@/components/runs/run-sheet';
import { Button } from '@/components/ui/button';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { threadItems } from '@/lib/thread-timeline';
import type { ThreadItem } from '@/lib/thread-timeline';
import { cn } from '@/lib/utils';
import { inbox } from '@/routes';
import documentRoutes from '@/routes/knowledge/documents';
import knowledgeRoutes from '@/routes/knowledge';
import contributionRoutes from '@/routes/knowledge/contributions';
import entityLinkRoutes from '@/routes/knowledge/entity-links';
import type {
    EntityChip,
    RunClaims,
    RunSheetData,
    ThreadFeedback,
    ThreadMessage as Message,
} from '@/types';

type Props = {
    currentId: number;
    canReview: boolean;
    subject: string | null;
    mailbox: string | null;
    participants: string[];
    /** What the conversation is about. */
    entities: EntityChip[];
    entityAwareness: boolean;
    /** Oldest first. */
    messages: Message[];
    /** Names in it nobody placed yet. */
    unplaced: RunClaims['unplaced'];
    /** Everything about one run, when `?run=` asks for it. */
    sheet: RunSheetData | null;
};

const SORT_KEY = 'howy.thread.newest-first';

const rememberedSort = (): boolean => {
    try {
        return localStorage.getItem(SORT_KEY) === '1';
    } catch {
        return false;
    }
};

/**
 * A thread as a timeline: the emails in full, and in between, smaller, what
 * Howy did with each of them and what people said of that.
 */
export default function EmailShow({
    currentId,
    canReview,
    subject,
    mailbox,
    participants,
    entities,
    entityAwareness,
    messages,
    unplaced,
    sheet,
}: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const keptOut = useKeptOut();

    // A reply that comes in, or Howy reading one, shows as it happens.
    useAccountUpdates('mail', ['messages']);
    useAccountUpdates('runs', ['messages', 'sheet']);

    const title = subject || t('(no subject)');
    const details = useRunSheet(
        messages.flatMap((message) => message.runs),
        sheet,
    );
    const [newestFirst, setNewestFirst] = useState(rememberedSort);
    const [mailsOnly, setMailsOnly] = useState(false);

    // A short thread is open; of a long one the last two emails are, and the
    // one that was opened. Everything older is one line until clicked.
    const [toggled, setToggled] = useState<Record<number, boolean>>({});
    const isOpen = (message: Message, index: number) =>
        toggled[message.id] ??
        (messages.length <= 3 ||
            index >= messages.length - 2 ||
            message.id === currentId);

    const items = threadItems(messages).filter(
        (item) => !mailsOnly || item.type === 'message',
    );
    const shown = newestFirst ? [...items].reverse() : items;

    const scrollTo = (id: number, behavior: ScrollBehavior) =>
        requestAnimationFrame(() =>
            document
                .getElementById(messageAnchor(id))
                ?.scrollIntoView({ behavior, block: 'start' }),
        );

    // Oldest first, the email that was opened is further down.
    useEffect(() => {
        if (!rememberedSort() && messages.length > 2) {
            scrollTo(currentId, 'auto');
        }
        // Only when a thread is opened, not when something in it changes.
        // oxlint-disable-next-line react-hooks/exhaustive-deps
    }, [currentId]);

    const jumpTo = (id: number) => {
        setToggled((current) => ({ ...current, [id]: true }));
        scrollTo(id, 'smooth');
    };

    const sort = () => {
        const next = !newestFirst;
        setNewestFirst(next);

        try {
            localStorage.setItem(SORT_KEY, next ? '1' : '0');
        } catch {
            // Kept for this visit only.
        }
    };

    const waitingRuns = messages.flatMap((message) =>
        message.runs.filter((run) => run.waitsFor !== null),
    );
    const waiting = new Set(waitingRuns.map((run) => run.id)).size;
    // Of one email: its own page. Of several: the list they are on.
    const oneEmail =
        messages.filter((message) =>
            message.runs.some((run) => run.waitsFor !== null),
        ).length === 1;
    const waitingLabel =
        waiting === 1
            ? t('1 thing waits for approval')
            : t(':count things wait for approval', { count: waiting });

    const meta = [
        messages.length === 1
            ? t('1 message')
            : t(':count messages', { count: messages.length }),
        participants.join(', '),
        mailbox,
    ].filter(Boolean);

    /** The time of day; with the day when that is not the email's own. */
    const timeOf = (value: string | null, message?: Message) => {
        if (value === null) {
            return null;
        }

        const day = (date: string) => formatDate(date, { dateStyle: 'short' });
        const sameDay =
            message?.receivedAt && day(message.receivedAt) === day(value);

        return formatDate(
            value,
            sameDay
                ? { dateStyle: undefined, timeStyle: 'short' }
                : {
                      dateStyle: undefined,
                      day: 'numeric',
                      month: 'short',
                      hour: 'numeric',
                      minute: '2-digit',
                  },
        );
    };

    const placeOf = (index: number): TimelinePlace => ({
        first: index === 0,
        last: index === shown.length - 1,
        // Emails stand apart; what Howy did in between sits close together.
        gap:
            index > 0 &&
            (shown[index].type === 'message' ||
                shown[index - 1].type === 'message')
                ? shown[index].type === shown[index - 1].type
                    ? 16
                    : 8
                : 0,
    });

    const render = (item: ThreadItem, place: TimelinePlace) => {
        switch (item.type) {
            case 'message':
                return (
                    <ThreadMessage
                        key={item.key}
                        message={item.message}
                        place={place}
                        open={isOpen(
                            item.message,
                            messages.indexOf(item.message),
                        )}
                        onToggle={() =>
                            setToggled((current) => ({
                                ...current,
                                [item.message.id]: !isOpen(
                                    item.message,
                                    messages.indexOf(item.message),
                                ),
                            }))
                        }
                        onJump={jumpTo}
                        canReview={canReview}
                    />
                );
            case 'run':
                return (
                    <RunLine
                        key={item.key}
                        run={item.run}
                        siblings={item.siblings}
                        place={place}
                        time={timeOf(
                            item.run.startedAt ?? item.run.createdAt,
                            item.message,
                        )}
                        canReview={canReview}
                        onDetails={(run) => details.open(run.id)}
                    />
                );
            case 'reading':
                return (
                    <TimelineItem
                        key={item.key}
                        place={place}
                        center={22}
                        node={<TimelineNode tone="busy" />}
                    >
                        <p
                            role="status"
                            className="flex min-h-11 items-center text-[13px] text-cc-muted"
                        >
                            <span>
                                <span className="font-semibold text-cc-ink">
                                    {t('Reading')}
                                </span>{' '}
                                {t('this email')}
                            </span>
                        </p>
                    </TimelineItem>
                );
            case 'left':
                return (
                    <TimelineItem
                        key={item.key}
                        place={place}
                        center={22}
                        node={<TimelineDot />}
                    >
                        <div className="flex min-h-11 flex-wrap items-center gap-x-3 gap-y-1.5 py-2 text-[13px] text-cc-subtle">
                            <span>
                                <WithHowy text={item.left.label} />
                            </span>
                            {item.left.emails.map((email) => (
                                <EmailSourceChip
                                    key={email.id}
                                    subject={email.subject || t('(no subject)')}
                                    emailId={email.id}
                                />
                            ))}
                        </div>
                    </TimelineItem>
                );
            case 'attachment':
                return (
                    <TimelineItem
                        key={item.key}
                        place={place}
                        center={22}
                        node={
                            <TimelineNode tone="quiet">
                                {item.attachment.decision === 'known' ? (
                                    <Minus className="size-[13px]" />
                                ) : (
                                    <FileX className="size-[13px]" />
                                )}
                            </TimelineNode>
                        }
                    >
                        <div className="flex min-h-11 flex-wrap items-center gap-x-1.5 gap-y-2 py-2 text-[13px] text-cc-muted">
                            <span className="font-semibold text-cc-ink">
                                {item.attachment.decision === 'known'
                                    ? item.attachment.unapproved
                                        ? t('Known, not approved yet:')
                                        : t('Already known:')
                                    : item.attachment.keptOut
                                      ? t('Kept out')
                                      : t('Left out')}
                            </span>
                            {item.attachment.documentId ? (
                                <Link
                                    href={documentRoutes.show(
                                        item.attachment.documentId,
                                    )}
                                    className="underline underline-offset-4 hover:text-cc-ink"
                                >
                                    {item.attachment.filename}
                                </Link>
                            ) : (
                                <span>{item.attachment.filename}</span>
                            )}
                            {item.attachment.decision !== 'known' && (
                                <span className="text-cc-subtle">
                                    {'· '}
                                    {item.attachment.keptOut
                                        ? keptOut(item.attachment.keptOut)
                                        : (item.attachment.reason ??
                                          item.attachment.decisionLabel)}
                                </span>
                            )}
                            {canReview && item.attachment.canAdd && (
                                <ProcessAnyway
                                    emailId={item.attachment.emailId}
                                    index={item.attachment.index}
                                />
                            )}
                        </div>
                    </TimelineItem>
                );
            case 'feedback':
                return (
                    <FeedbackLine
                        key={item.key}
                        feedback={item.feedback}
                        place={place}
                        time={timeOf(item.feedback.at)}
                    />
                );
        }
    };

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
                    <div className="flex min-w-0 flex-col gap-1.5">
                        <h1 className="text-[26px] leading-[1.2] font-semibold tracking-[-0.02em] break-words">
                            {title}
                        </h1>
                        <p className="cc-caption break-words">
                            {meta.join(' · ')}
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <EntityChips
                                target="thread"
                                chips={entities}
                                url={entityLinkRoutes.email.url(currentId)}
                                canManage={canReview && entityAwareness}
                                title={t('What is this conversation about?')}
                            />
                            <UnplacedChips
                                names={unplaced}
                                className="min-h-9 text-[13px]"
                            />
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2.5">
                        {waiting > 0 &&
                            (canReview ? (
                                <Link
                                    href={
                                        oneEmail
                                            ? contributionRoutes.show(
                                                  waitingRuns[0].id,
                                              )
                                            : knowledgeRoutes.approvals()
                                    }
                                    className="cc-tag cc-tag-pending min-h-10 px-4 text-[13px] hover:underline"
                                >
                                    {waitingLabel}
                                </Link>
                            ) : (
                                <span className="cc-tag cc-tag-pending min-h-10 px-4 text-[13px]">
                                    {waitingLabel}
                                </span>
                            ))}
                        {items.length > 1 && (
                            <Button
                                variant="outline"
                                className="h-10"
                                onClick={sort}
                                aria-label={t('Sort: :order', {
                                    order: newestFirst
                                        ? t('Newest first')
                                        : t('Oldest first'),
                                })}
                            >
                                <ArrowDownUp />
                                {newestFirst
                                    ? t('Newest first')
                                    : t('Oldest first')}
                            </Button>
                        )}
                        <div
                            role="group"
                            aria-label={t('What to show')}
                            className="flex gap-1 rounded-full bg-cc-border p-1"
                        >
                            {[false, true].map((only) => (
                                <button
                                    key={String(only)}
                                    type="button"
                                    aria-pressed={mailsOnly === only}
                                    onClick={() => setMailsOnly(only)}
                                    className={cn(
                                        'min-h-8 cursor-pointer rounded-full px-4 text-[13px] font-semibold',
                                        mailsOnly === only
                                            ? 'bg-cc-ink text-cc-bg'
                                            : 'text-cc-ink hover:bg-cc-raised',
                                    )}
                                >
                                    {only ? t('Emails only') : t('Everything')}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>

                <ol className="flex flex-col">
                    {shown.map((item, index) => render(item, placeOf(index)))}
                </ol>
            </div>

            <RunSheet {...details.sheet} canReview={canReview} />
        </>
    );
}

/**
 * What someone said of an answer, on the same line as a run: it is something
 * to work with, not a remark in the margin.
 */
function FeedbackLine({
    feedback,
    place,
    time,
}: {
    feedback: ThreadFeedback;
    place: TimelinePlace;
    time: string | null;
}) {
    const t = useTranslations();
    const valuable = feedback.rating === 'valuable';

    return (
        <TimelineItem
            place={place}
            center={22}
            node={
                <TimelineNode tone={valuable ? 'good' : 'waiting'}>
                    {valuable ? (
                        <ThumbsUp className="size-[13px]" />
                    ) : (
                        <MessageSquareMore className="size-[13px]" />
                    )}
                </TimelineNode>
            }
        >
            <div className="flex min-w-0 flex-col gap-1 py-[11px] pr-[22px] text-[13px] leading-[1.45] text-cc-muted">
                <div className="flex gap-2">
                    <span className="min-w-0 flex-1">
                        <span className="font-semibold text-cc-ink">
                            {t('Feedback')}
                        </span>{' '}
                        {t('from :name:', { name: feedback.from ?? '' })}{' '}
                        <span
                            className={cn(
                                'font-semibold',
                                valuable
                                    ? 'text-cc-decision-fg'
                                    : 'text-cc-pending-fg',
                            )}
                        >
                            {feedback.ratingLabel}
                        </span>
                    </span>
                    {time && (
                        <span className="shrink-0 text-cc-subtle">{time}</span>
                    )}
                </div>
                {feedback.note && (
                    <p className="text-[14px] leading-[1.55] break-words text-cc-ink">
                        “{feedback.note}”
                    </p>
                )}
            </div>
        </TimelineItem>
    );
}
