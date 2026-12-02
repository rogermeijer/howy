import { Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { WithHowy } from '@/components/brand/howy-name';
import { StatementDecision } from '@/components/mail/statement-decision';
import type { NodeTone, TimelinePlace } from '@/components/mail/timeline';
import { TimelineItem, TimelineNode } from '@/components/mail/timeline';
import { RerunButton, RunIcon } from '@/components/runs/run-card';
import { RunDetails } from '@/components/runs/run-details';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import activity from '@/routes/activity';
import documentRoutes from '@/routes/knowledge/documents';
import type { Auth, DetailedRun } from '@/types';

type Translate = ReturnType<typeof useTranslations>;

type Line = {
    lead: string;
    text: string;
    tone: NodeTone;
    /** Only for what someone should notice. */
    tag?: string;
};

/**
 * One run between the emails of its thread, in a few words. It opens to why,
 * on what grounds and what came of it.
 */
export function RunLine({
    run,
    siblings,
    place,
    time,
    canReview,
}: {
    run: DetailedRun;
    /** Every run of the same email. */
    siblings: DetailedRun[];
    place: TimelinePlace;
    time: string | null;
    canReview: boolean;
}) {
    const t = useTranslations();
    const { auth } = usePage<{ auth: Auth }>().props;
    const line = lineOf(run, siblings, t);
    // An answer Howy kept to itself is there for people to judge.
    const [open, setOpen] = useState(
        (run.kind === 'answer' && run.outcome === 'unsure') ||
            (canReview && run.waitsFor !== null),
    );
    const failed = run.status === 'failed';

    return (
        <TimelineItem
            place={place}
            center={22}
            node={
                <TimelineNode tone={line.tone}>
                    <RunIcon kind={run.kind} className="size-[13px]" />
                </TimelineNode>
            }
        >
            <div className="flex min-w-0 flex-col">
                <button
                    type="button"
                    onClick={() => setOpen((current) => !current)}
                    aria-expanded={open}
                    className="flex min-h-11 cursor-pointer items-center gap-2 text-left text-[13px] leading-[1.45] text-cc-muted hover:text-cc-ink"
                >
                    <span className="min-w-0 flex-1 py-2">
                        <span className="font-semibold text-cc-ink">
                            {line.lead}
                        </span>{' '}
                        <WithHowy text={line.text} />
                        {line.tag && (
                            <span
                                className={cn(
                                    'ml-2 inline-block rounded-full px-2.5 py-0.5 text-[12px] font-semibold whitespace-nowrap',
                                    line.tone === 'warning'
                                        ? 'bg-cc-action-bg text-cc-action-fg'
                                        : 'bg-cc-pending-bg text-cc-pending-fg',
                                )}
                            >
                                {line.tag}
                            </span>
                        )}
                    </span>
                    {time && (
                        <span className="shrink-0 text-cc-subtle">{time}</span>
                    )}
                    <ChevronDown
                        className={cn(
                            'size-3.5 shrink-0 transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </button>
                {open && (
                    <div className="mt-0.5 mb-3 flex flex-col gap-4 rounded-[14px] border border-cc-border bg-cc-panel px-4 py-4 sm:px-5">
                        {run.error && (
                            <p className="text-[13px] text-cc-action-fg">
                                {run.error}
                            </p>
                        )}
                        <RunDetails
                            details={run.details}
                            inThread
                            decision={
                                canReview && run.email
                                    ? (statement) =>
                                          (statement.review === 'pending' ||
                                              (statement.senderRequest !==
                                                  null &&
                                                  !statement.senderRequest
                                                      .handled)) && (
                                              <StatementDecision
                                                  emailId={run.email!.id}
                                                  statement={statement}
                                              />
                                          )
                                    : undefined
                            }
                        />
                        <div className="flex flex-wrap items-center gap-x-5 gap-y-2 text-[13px] font-semibold">
                            {run.document && (
                                <Link
                                    href={documentRoutes.show(run.document.id)}
                                    className="inline-flex min-h-10 items-center underline underline-offset-4"
                                >
                                    {run.waitsFor && canReview
                                        ? t('Review document')
                                        : t('Open document')}
                                </Link>
                            )}
                            {auth.isAccountAdmin && (
                                <Link
                                    href={activity.show(run.id)}
                                    className="inline-flex min-h-10 items-center underline underline-offset-4"
                                >
                                    {t('See every step')}
                                </Link>
                            )}
                            {failed && <RerunButton run={run} />}
                        </div>
                    </div>
                )}
            </div>
        </TimelineItem>
    );
}

/** English source strings, translated where they are put together. */
function lineOf(run: DetailedRun, siblings: DetailedRun[], t: Translate): Line {
    const line =
        run.kind === 'read'
            ? readLine(run, siblings, t)
            : run.kind === 'answer'
              ? answerLine(run, t)
              : learnLine(run, t);

    // Waiting for a document or a person further down the tree is theirs to say.
    if (run.status === 'queued' || isUnderway(run)) {
        return { ...line, tone: 'busy', tag: undefined };
    }

    if (run.status === 'failed' && !(run.kind === 'read' && readItself(run))) {
        return { ...line, tone: 'warning', tag: t('Failed') };
    }

    if (run.status === 'cancelled') {
        return { ...line, tone: 'quiet', tag: t('Stopped') };
    }

    if (run.waitsFor !== null) {
        return { ...line, tone: 'waiting', tag: t('Waits for approval') };
    }

    return line;
}

/** Read, whatever the runs it set off are still doing. */
const readItself = (run: DetailedRun) => run.details.reading !== null;

const isUnderway = (run: DetailedRun) =>
    run.status === 'running' && !(run.kind === 'read' && readItself(run));

function readLine(
    run: DetailedRun,
    siblings: DetailedRun[],
    t: Translate,
): Line {
    const reading = run.details.reading;

    if (reading === null) {
        return run.status === 'failed'
            ? { lead: t('Reading'), text: t('did not work'), tone: 'warning' }
            : { lead: t('Reading'), text: t('this email'), tone: 'busy' };
    }

    const answers = siblings.some((item) => item.kind === 'answer');
    const learns = siblings.some(
        (item) => item.kind === 'learn' && item.document === null,
    );
    const takesIn = siblings.some((item) => item.document !== null);
    const asked = reading.intent === 'question';

    const how =
        answers && learns
            ? t('as a question and as new information')
            : answers
              ? t('as a question to Howy')
              : learns
                ? t('as new information')
                : takesIn
                  ? t('and took in what came with it')
                  : asked
                    ? t('as a question, not answered')
                    : t('and found nothing to do');

    const context = reading.context.length;

    return {
        lead: t('Read'),
        text:
            context === 0
                ? how
                : how +
                  ', ' +
                  (context === 1
                      ? t('with 1 earlier email')
                      : t('with :count earlier emails', { count: context })),
        tone: 'quiet',
    };
}

function answerLine(run: DetailedRun, t: Translate): Line {
    const answer = run.details.answer;
    const reply = run.details.reply;
    const percent = Math.round((answer?.confidence ?? 0) * 100);
    const count = answer?.citations.length ?? 0;

    if (run.outcome === null) {
        return {
            lead: t('Answering'),
            text:
                run.status === 'failed' ? t('did not work') : t('the question'),
            tone: 'quiet',
        };
    }

    if (run.outcome === 'unsure') {
        return {
            lead: t('Answer not sent:'),
            text: t('only :percent% sure', { percent }),
            tone: 'waiting',
            tag: t('Not sure enough'),
        };
    }

    const from =
        run.outcome === 'not_found'
            ? { lead: t('No answer found'), text: t('in the knowledge base') }
            : {
                  lead: t('Answered'),
                  text: [
                      count === 1
                          ? t('from 1 source')
                          : t('from :count sources', { count }),
                      answer?.confidence !== null && answer !== null
                          ? t(':percent% sure', { percent })
                          : null,
                  ]
                      .filter(Boolean)
                      .join(', '),
              };

    // Worded, but the email did not go out.
    if (reply !== null && reply.status !== 'sent') {
        return {
            ...from,
            tone: reply.status === 'failed' ? 'warning' : 'waiting',
            tag: reply.statusLabel,
        };
    }

    return { ...from, tone: 'quiet' };
}

function learnLine(run: DetailedRun, t: Translate): Line {
    const busy = run.outcome === null && run.status !== 'failed';
    const lead = busy ? t('Learning') : t('Learned');

    if (run.document !== null || run.details.document !== null) {
        const title = run.document?.title ?? run.title ?? '';
        const facts = run.details.document?.facts ?? 0;

        return {
            lead:
                run.outcome === 'rejected'
                    ? t('Kept out')
                    : run.outcome === 'duplicate'
                      ? t('Already known:')
                      : lead,
            text:
                run.outcome === 'rejected' || run.outcome === 'duplicate'
                    ? title
                    : busy || facts === 0
                      ? t('from :title', { title })
                      : facts === 1
                        ? t('from :title, 1 fact', { title })
                        : t('from :title, :count facts', {
                              title,
                              count: facts,
                          }),
            tone: 'quiet',
        };
    }

    const count = run.details.statements.length;

    if (run.status === 'failed') {
        return {
            lead: t('Learning'),
            text: t('did not work'),
            tone: 'warning',
        };
    }

    if (busy || count === 0) {
        return { lead, text: t('from this email'), tone: 'quiet' };
    }

    if (run.outcome === 'duplicate') {
        return {
            lead: t('Already known:'),
            text:
                count === 1
                    ? t('the 1 statement in this email')
                    : t('all :count statements in this email', { count }),
            tone: 'quiet',
        };
    }

    return {
        lead: run.outcome === 'rejected' ? t('Kept out') : lead,
        text:
            count === 1
                ? t('1 statement from this email')
                : t(':count statements from this email', { count }),
        tone: 'quiet',
    };
}
