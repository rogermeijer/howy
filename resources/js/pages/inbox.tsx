import { Form, Head, Link, router } from '@inertiajs/react';
import {
    ArrowRight,
    FileText,
    Inbox as InboxIcon,
    Mail,
    Paperclip,
    RotateCw,
} from 'lucide-react';
import { WithHowy } from '@/components/brand/howy-name';
import { Pager } from '@/components/admin/pager';
import { PageHeader } from '@/components/cc/page-header';
import { InterpretationTag } from '@/components/mail/interpretation-tag';
import { RatingTag } from '@/components/mail/rating-tag';
import { MailboxBanner } from '@/components/mailboxes/mailbox-banner';
import { claimsText, UnplacedChips } from '@/components/runs/run-claims';
import { RunIcon } from '@/components/runs/run-card';
import { RunTag } from '@/components/runs/run-tag';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { inbox } from '@/routes';
import emailRoutes from '@/routes/emails';
import inboxRuns from '@/routes/inbox/runs';
import contributionRoutes from '@/routes/knowledge/contributions';
import entityRoutes from '@/routes/knowledge/entities';
import type {
    Auth,
    InterpretationBrief,
    Option,
    Paginated,
    RunClaims,
    RunKind,
    RunState,
} from '@/types';
import { usePage } from '@inertiajs/react';

type InboxRun = RunState & {
    id: number;
    kind: RunKind;
    kindLabel: string;
    /** The document a run of a mail learns from. */
    title: string | null;
    claims: RunClaims | null;
};

type InboxRow = {
    key: string;
    type: 'thread' | 'document' | 'run';
    source: 'mail' | 'upload' | 'manual';
    sourceLabel: string;
    /** Opens the thread at this mail. */
    emailId: number | null;
    /** Opens the timeline of this run's conversation. */
    runId: number | null;
    title: string | null;
    people: string[];
    snippet: string | null;
    at: string | null;
    count: number;
    hasAttachments: boolean;
    interpretation: InterpretationBrief | null;
    /** What it is about; nothing is the whole organisation. */
    about: {
        linkId: number | null;
        id: number | null;
        name: string;
        type: string;
    }[];
    /** Where a correction moves it, while that is judged or waits. */
    moving: { from: string | null; to: string | null } | null;
    runs: InboxRun[];
    /** Names nobody placed yet. */
    unplaced: RunClaims['unplaced'];
    waiting: { runId: number; step: string | null } | null;
    failed: { runId: number; error: string | null; canRerun: boolean } | null;
};

type Filters = {
    status: string | null;
    kind: string | null;
    trigger: string | null;
    source: string | null;
    about: string | null;
    all: boolean;
};

type Props = {
    conversations: Paginated<InboxRow>;
    filters: Filters;
    counts: { waiting: number; failed: number };
    options: {
        statuses: Option[];
        kinds: Option[];
        triggers: Option[];
        sources: Option[];
        about: (Option & { group: string })[];
    };
    entityAwareness: boolean;
    hasMailbox: boolean;
    canManageMailboxes: boolean;
};

const ORGANISATION = 'organisation';

/**
 * What came in and what Howy did with it: one card per conversation, a thread,
 * an upload or a run of its own, with what it is about and what waits.
 */
export default function Inbox({
    conversations,
    filters,
    counts,
    options,
    entityAwareness,
    hasMailbox,
    canManageMailboxes,
}: Props) {
    const t = useTranslations();

    // Mail that comes in, and what Howy makes of it, shows as it happens.
    useAccountUpdates('mail', ['conversations', 'counts']);
    useAccountUpdates('runs', ['conversations', 'counts']);

    const filter = (changes: Partial<Filters>) => {
        const next = { ...filters, ...changes };

        router.get(
            inbox.url({
                query: {
                    status: next.status ?? undefined,
                    kind: next.kind ?? undefined,
                    trigger: next.trigger ?? undefined,
                    source: next.source ?? undefined,
                    about: next.about ?? undefined,
                    all: next.all ? 1 : undefined,
                },
            }),
            {},
            { preserveState: true, preserveScroll: true },
        );
    };

    const quick = [
        { status: null, label: t('Everything') },
        {
            status: 'action_required',
            label: t('Waits for you · :count', { count: counts.waiting }),
        },
        {
            status: 'failed',
            label: t('Failed · :count', { count: counts.failed }),
        },
    ];

    const groups = [...new Set(options.about.map((option) => option.group))];
    const filtered =
        filters.status !== null ||
        filters.kind !== null ||
        filters.trigger !== null ||
        filters.source !== null ||
        filters.about !== null;

    return (
        <>
            <Head title={t('Inbox')} />

            <div className="flex flex-col gap-6">
                {!hasMailbox && (
                    <MailboxBanner canManage={canManageMailboxes} />
                )}

                <PageHeader
                    title={t('Inbox')}
                    description={
                        <WithHowy
                            text={t(
                                'What came in and what Howy did with it: where it stands and what waits for you.',
                            )}
                        />
                    }
                    actions={
                        <div
                            role="group"
                            aria-label={t('Show')}
                            className="flex gap-1 rounded-full bg-cc-border p-1"
                        >
                            {quick.map((item) => (
                                <button
                                    key={item.label}
                                    type="button"
                                    aria-pressed={
                                        filters.status === item.status
                                    }
                                    onClick={() =>
                                        filter({ status: item.status })
                                    }
                                    className={cn(
                                        'min-h-9 cursor-pointer rounded-full px-4 text-[13px] font-semibold',
                                        filters.status === item.status
                                            ? 'bg-cc-ink text-cc-bg'
                                            : 'text-cc-ink hover:bg-cc-raised',
                                    )}
                                >
                                    {item.label}
                                </button>
                            ))}
                        </div>
                    }
                />

                <div className="flex flex-wrap items-center gap-2.5">
                    <Choice
                        label={t('Source')}
                        value={filters.source}
                        every={t('Every source')}
                        onChange={(source) => filter({ source })}
                    >
                        {options.sources.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </Choice>
                    {entityAwareness && (
                        <Choice
                            label={t('About')}
                            value={filters.about}
                            every={t('Anything')}
                            onChange={(about) => filter({ about })}
                            strong
                        >
                            <SelectItem value={ORGANISATION}>
                                {t('Whole organisation')}
                            </SelectItem>
                            {groups.map((group) => (
                                <SelectGroup key={group}>
                                    <SelectLabel>{group}</SelectLabel>
                                    {options.about
                                        .filter(
                                            (option) => option.group === group,
                                        )
                                        .map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                </SelectGroup>
                            ))}
                        </Choice>
                    )}
                    <Choice
                        label={t('Status')}
                        value={filters.status}
                        every={t('Every status')}
                        onChange={(status) => filter({ status })}
                    >
                        {options.statuses.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </Choice>
                    <Choice
                        label={t('Kind')}
                        value={filters.kind}
                        every={t('Every kind')}
                        onChange={(kind) => filter({ kind })}
                    >
                        {options.kinds.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </Choice>
                    <Choice
                        label={t('Trigger')}
                        value={filters.trigger}
                        every={t('Every trigger')}
                        onChange={(trigger) => filter({ trigger })}
                    >
                        {options.triggers.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </Choice>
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

                {conversations.data.length === 0 ? (
                    filtered || filters.all ? (
                        <div className="cc-panel cc-caption px-6 py-10 text-center">
                            {t('Nothing to show here yet.')}
                        </div>
                    ) : (
                        <div className="cc-panel flex flex-col items-center gap-3 px-6 py-[72px] text-center">
                            <div className="flex size-14 items-center justify-center rounded-2xl bg-cc-raised text-cc-subtle">
                                <InboxIcon
                                    className="size-7"
                                    strokeWidth={1.75}
                                />
                            </div>
                            <p className="text-[15px] font-semibold">
                                {t('No emails yet')}
                            </p>
                            <p className="cc-caption max-w-[420px]">
                                <WithHowy
                                    text={t(
                                        'As soon as a mailbox is connected or you put Howy in CC, your emails show up here with their interpretation.',
                                    )}
                                />
                            </p>
                        </div>
                    )
                ) : (
                    <ul className="flex flex-col gap-2">
                        {conversations.data.map((row) => (
                            <Card
                                key={row.key}
                                row={row}
                                entityAwareness={entityAwareness}
                            />
                        ))}
                    </ul>
                )}

                <Pager
                    page={conversations}
                    previousLabel={t('Newer')}
                    nextLabel={t('Older')}
                />
            </div>
        </>
    );
}

function Choice({
    label,
    value,
    every,
    onChange,
    strong = false,
    children,
}: {
    label: string;
    value: string | null;
    every: string;
    onChange: (value: string | null) => void;
    /** What it is about stands out from the rest. */
    strong?: boolean;
    children: React.ReactNode;
}) {
    return (
        <Select
            value={value ?? 'all'}
            onValueChange={(picked) =>
                onChange(picked === 'all' ? null : picked)
            }
        >
            <SelectTrigger
                aria-label={label}
                className={cn(
                    'h-11 w-full bg-cc-panel sm:w-[190px]',
                    strong && 'border-[1.5px] border-cc-ink font-semibold',
                )}
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="all">{every}</SelectItem>
                {children}
            </SelectContent>
        </Select>
    );
}

function Card({
    row,
    entityAwareness,
}: {
    row: InboxRow;
    entityAwareness: boolean;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const { auth } = usePage<{ auth: Auth }>().props;

    const href =
        row.emailId !== null
            ? emailRoutes.show(row.emailId)
            : inboxRuns.show(row.runId ?? 0);

    const time = (value: string) => {
        const date = new Date(value);
        const today = new Date().toDateString() === date.toDateString();

        return formatDate(
            value,
            today
                ? { dateStyle: undefined, timeStyle: 'short' }
                : { dateStyle: undefined, day: 'numeric', month: 'short' },
        );
    };

    return (
        <li
            className={cn(
                'grid grid-cols-[40px_minmax(0,1fr)] gap-x-4 gap-y-2.5 rounded-[14px] border bg-cc-panel px-5 py-4 transition-[border-color,box-shadow] hover:border-cc-border-strong hover:shadow-[0_2px_8px_rgba(13,27,30,0.06)] sm:grid-cols-[40px_minmax(0,1fr)_auto] sm:px-6',
                row.waiting
                    ? 'border-cc-pending-fg/30'
                    : row.failed
                      ? 'border-cc-action-fg/30'
                      : 'border-cc-border',
            )}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-10 items-center justify-center rounded-xl',
                    row.type === 'document'
                        ? 'bg-cc-knowledge-bg text-cc-knowledge-fg'
                        : row.type === 'run'
                          ? 'bg-cc-question-bg text-cc-question-fg'
                          : 'bg-cc-raised text-cc-ink',
                )}
            >
                {row.type === 'thread' ? (
                    <Mail className="size-[18px]" strokeWidth={1.8} />
                ) : row.type === 'document' ? (
                    <FileText className="size-[18px]" strokeWidth={1.8} />
                ) : (
                    <RunIcon
                        kind={row.runs[0]?.kind ?? 'link'}
                        className="size-[18px]"
                    />
                )}
            </span>

            <div className="flex min-w-0 flex-col gap-1">
                <div className="cc-caption flex flex-wrap items-center gap-2">
                    {row.people.length > 0 && (
                        <span className="font-semibold text-cc-ink">
                            {row.people.join(', ')}
                        </span>
                    )}
                    {row.count > 1 && (
                        <span
                            className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-cc-raised px-1.5 text-[11px] font-semibold text-cc-ink"
                            aria-label={t(':count messages', {
                                count: row.count,
                            })}
                        >
                            {row.count}
                        </span>
                    )}
                    <span>
                        {row.people.length > 0 && '· '}
                        {row.sourceLabel}
                    </span>
                    {row.hasAttachments && (
                        <Paperclip
                            className="size-3.5"
                            aria-label={t('Attachment')}
                        />
                    )}
                </div>
                <Link
                    href={href}
                    className="text-[15px] leading-[1.4] font-semibold hover:underline hover:underline-offset-4"
                >
                    {row.title || t('(no subject)')}
                </Link>
                {row.snippet && (
                    <p className="text-[14px] text-cc-muted sm:truncate">
                        {row.snippet}
                    </p>
                )}
                {entityAwareness && <About row={row} />}
            </div>

            <div className="col-start-2 flex flex-wrap items-center gap-2 sm:col-start-3 sm:row-start-1 sm:flex-col sm:items-end">
                {row.at && <span className="cc-caption">{time(row.at)}</span>}
                {row.type === 'thread' && (
                    <InterpretationTag interpretation={row.interpretation} />
                )}
                {row.interpretation?.rating &&
                    row.interpretation.ratingLabel && (
                        <RatingTag
                            rating={row.interpretation.rating}
                            label={row.interpretation.ratingLabel}
                        />
                    )}
            </div>

            {row.runs.length > 0 && (
                <ul className="col-start-2 flex flex-col gap-1.5 border-t border-dashed border-cc-border pt-2.5 sm:col-end-4">
                    {row.runs.map((run) => (
                        <li
                            key={run.id}
                            className="flex items-start gap-2 text-[13px] leading-[1.5] text-cc-muted"
                        >
                            <RunIcon
                                kind={run.kind}
                                className="mt-[3px] size-4 shrink-0"
                            />
                            <span className="min-w-0 flex-1">
                                <span className="font-semibold text-cc-ink">
                                    {run.kindLabel}
                                </span>
                                {[run.title, claimsText(run.claims, t)]
                                    .filter(Boolean)
                                    .map((part) => ` · ${part}`)
                                    .join('')}
                                <RunTag
                                    run={run}
                                    className="ml-2 align-middle"
                                />
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {row.waiting && (
                <div className="col-start-2 flex flex-wrap items-center gap-3 rounded-xl bg-cc-pending-bg px-4 py-2.5 sm:col-end-4">
                    <span className="min-w-[200px] flex-1 text-[13px] font-semibold text-cc-pending-fg">
                        {row.waiting.step
                            ? t('Waits for: :step', { step: row.waiting.step })
                            : t('Something waits for someone')}
                    </span>
                    <Button className="h-10" asChild>
                        <Link href={contributionRoutes.show(row.waiting.runId)}>
                            {auth.isAccountAdmin ? t('Check') : t('Look at it')}
                        </Link>
                    </Button>
                </div>
            )}

            {!row.waiting && row.failed && (
                <div className="col-start-2 flex flex-wrap items-center gap-3 rounded-xl bg-cc-action-bg px-4 py-2.5 sm:col-end-4">
                    <span className="min-w-[200px] flex-1 text-[13px] font-semibold text-cc-action-fg">
                        {row.failed.error ?? t('Failed')}
                    </span>
                    {auth.isAccountAdmin && row.failed.canRerun && (
                        <Form
                            {...inboxRuns.rerun.form(row.failed.runId)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    className="h-10"
                                    disabled={processing}
                                >
                                    <RotateCw />
                                    {t('Run again')}
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
            )}
        </li>
    );
}

/**
 * What it is about: the clients or projects by name and kind, or the whole
 * organisation; while a correction moves it, from where to where.
 */
function About({ row }: { row: InboxRow }) {
    const t = useTranslations();
    const chip =
        'inline-flex min-h-7 items-center gap-1.5 rounded-full border-[1.5px] px-2.5 text-[12px] font-semibold';

    if (row.moving) {
        return (
            <div className="flex flex-wrap gap-1.5 pt-1">
                <span
                    className={cn(
                        chip,
                        'border-dashed border-cc-pending-fg bg-cc-pending-bg text-cc-pending-fg',
                    )}
                >
                    <span className="line-through">
                        {row.moving.from ?? t('Whole organisation')}
                    </span>
                    <ArrowRight className="size-3" />
                    {row.moving.to ?? t('Whole organisation')}
                </span>
            </div>
        );
    }

    return (
        <div className="flex flex-wrap gap-1.5 pt-1">
            {row.about.length === 0 && row.unplaced.length > 0 ? null : row
                  .about.length === 0 ? (
                <span
                    className={cn(
                        chip,
                        'border-cc-border bg-cc-bg text-cc-muted',
                    )}
                >
                    {t('Whole organisation')}
                </span>
            ) : (
                row.about.map((entity) =>
                    entity.id === null ? (
                        <span
                            key={entity.name}
                            className={cn(
                                chip,
                                'border-cc-border-strong bg-cc-panel text-cc-ink',
                            )}
                        >
                            {entity.name}
                            <span className="font-medium text-cc-muted">
                                {entity.type}
                            </span>
                        </span>
                    ) : (
                        <Link
                            key={entity.id}
                            href={entityRoutes.show(entity.id)}
                            className={cn(
                                chip,
                                'border-cc-border-strong bg-cc-panel text-cc-ink hover:border-cc-ink',
                            )}
                        >
                            {entity.name}
                            <span className="font-medium text-cc-muted">
                                {entity.type}
                            </span>
                        </Link>
                    ),
                )
            )}
            <UnplacedChips names={row.unplaced} />
        </div>
    );
}
