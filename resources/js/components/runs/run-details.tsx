import { Link, usePage } from '@inertiajs/react';
import { CircleHelp, Sparkles } from 'lucide-react';
import type { ReactNode } from 'react';
import { formatCost, formatLatency } from '@/components/admin/format';
import { Confidence } from '@/components/cc/confidence';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { Tag } from '@/components/cc/tag';
import {
    EmailSourceChip,
    SourceChip,
} from '@/components/knowledge/source-chip';
import { ProcessAnyway, useKeptOut } from '@/components/mail/kept-out';
import { RatingTag } from '@/components/mail/rating-tag';
import { SenderRequestNote } from '@/components/mail/sender-request';
import { SourceLink, StatementCard } from '@/components/mail/statement-card';
import { ReadingReasons } from '@/components/runs/reading-reasons';
import { useFormatDate } from '@/hooks/use-format-date';
import { MisfitNotice } from '@/components/knowledge/misfit-notice';
import { useTranslations } from '@/hooks/use-translations';
import aiCalls from '@/routes/admin/ai';
import documentRoutes from '@/routes/knowledge/documents';
import type {
    Auth,
    InterpretationSource,
    InterpretedStatement,
    LocalizationProps,
    RunDetails as Details,
} from '@/types';

/**
 * What a run was given, what it decided and why, and what came of it.
 */
export function RunDetails({
    details,
    inThread = false,
}: {
    details: Details;
    /** Between the emails of its thread: those are not repeated. */
    inThread?: boolean;
}) {
    const t = useTranslations();
    const sent = details.reply?.status === 'sent';

    return (
        <div className="flex flex-col gap-5">
            {details.reading && (
                <Reading reading={details.reading} inThread={inThread} />
            )}
            {details.answer && (
                <AnswerDetails
                    answer={details.answer}
                    inThread={inThread}
                    sent={sent}
                />
            )}
            {details.statements.length > 0 && (
                <Block title={t('Statements')}>
                    <ul className="flex flex-col gap-3">
                        {details.statements.map((statement) => (
                            <StatementCard
                                key={statement.id}
                                statement={statement}
                            >
                                <KnownAs statement={statement} />
                                <SenderRequestNote statement={statement} />
                                <Review statement={statement} />
                            </StatementCard>
                        ))}
                    </ul>
                </Block>
            )}
            {details.document && (
                <DocumentDetails document={details.document} />
            )}
            {details.reply && !(inThread && sent) && (
                <Reply reply={details.reply} />
            )}
            {details.calls.length > 0 && <Calls calls={details.calls} />}
        </div>
    );
}

function Reading({
    reading,
    inThread,
}: {
    reading: NonNullable<Details['reading']>;
    inThread: boolean;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const keptOut = useKeptOut();
    const { auth } = usePage<{ auth: Auth }>().props;

    return (
        <>
            {reading.text && !inThread && (
                <Block title={t('What came in')}>
                    <div className="flex flex-col gap-2 rounded-xl border border-cc-border bg-cc-bg px-4 py-3">
                        <span className="cc-caption">
                            {[
                                reading.from,
                                reading.receivedAt &&
                                    formatDate(reading.receivedAt, {
                                        dateStyle: 'medium',
                                        timeStyle: 'short',
                                    }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                        <p className="text-[14px] leading-[1.55] break-words whitespace-pre-line">
                            {reading.text}
                        </p>
                    </div>
                </Block>
            )}

            <Block title={t('How it was read')}>
                {reading.summary && (
                    <p className="text-[15px] leading-[1.55]">
                        {reading.summary}
                    </p>
                )}
                <Reasoning text={reading.reasoning} />
                <Facts
                    items={[
                        [
                            t('Read as'),
                            reading.intentLabel &&
                                [
                                    reading.intentLabel,
                                    reading.confidence !== null &&
                                        t(':percent% sure', {
                                            percent: Math.round(
                                                reading.confidence * 100,
                                            ),
                                        }),
                                ]
                                    .filter(Boolean)
                                    .join(' · '),
                        ],
                        [t('Role'), reading.modeLabel],
                        [
                            t('What Howy may do with the sender'),
                            reading.senderAccessLabel,
                        ],
                        [t('Language'), reading.language],
                    ]}
                />
            </Block>

            {(reading.decisions.length > 0 || reading.context.length > 0) && (
                <Block title={t('What followed, and why')}>
                    <ReadingReasons reading={reading} />
                </Block>
            )}

            {reading.attachments.length > 0 && (
                <Block title={t('Attachments')}>
                    <ul className="flex flex-col gap-2">
                        {reading.attachments.map((attachment) => (
                            <li
                                key={attachment.index}
                                className="flex flex-col gap-0.5 text-[14px]"
                            >
                                <span className="flex flex-wrap items-baseline gap-x-2">
                                    {attachment.documentId ? (
                                        <Link
                                            href={documentRoutes.show(
                                                attachment.documentId,
                                            )}
                                            className="font-semibold underline-offset-4 hover:underline"
                                        >
                                            {attachment.filename}
                                        </Link>
                                    ) : (
                                        <span className="font-semibold">
                                            {attachment.filename}
                                        </span>
                                    )}
                                    <span className="cc-caption">
                                        {attachment.keptOut
                                            ? t('Kept out')
                                            : (attachment.decisionLabel ??
                                              t('Not decided'))}
                                    </span>
                                </span>
                                {attachment.reason && (
                                    <span className="text-[13px] text-cc-muted">
                                        {attachment.reason}
                                    </span>
                                )}
                                {attachment.keptOut && (
                                    <span className="flex flex-wrap items-center gap-x-3 gap-y-2 text-[13px] text-cc-muted">
                                        {keptOut(attachment.keptOut)}
                                        {auth.isAccountAdmin &&
                                            attachment.canAdd && (
                                                <ProcessAnyway
                                                    emailId={attachment.emailId}
                                                    index={attachment.index}
                                                />
                                            )}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </Block>
            )}
        </>
    );
}

function AnswerDetails({
    answer,
    inThread,
    sent,
}: {
    answer: NonNullable<Details['answer']>;
    inThread: boolean;
    /** Went out as an email, which stands in the thread. */
    sent: boolean;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    return (
        <>
            <Block title={t('Question')}>
                <p className="text-[15px] leading-[1.55] font-medium">
                    {answer.question}
                </p>
                {answer.about.length > 0 && (
                    <span className="flex flex-wrap items-center gap-2 text-[13px] text-cc-muted">
                        {t('Answered for')}
                        <AboutTags about={answer.about} />
                    </span>
                )}
            </Block>

            <Block title={t('Answer')}>
                {inThread && sent ? null : answer.answer ? (
                    <p className="rounded-xl border border-cc-border bg-cc-bg px-4 py-3 text-[14px] leading-[1.6] whitespace-pre-line">
                        {answer.answer}
                    </p>
                ) : (
                    <p className="text-[14px] text-cc-muted">
                        {t('The knowledge base gave no answer.')}
                    </p>
                )}
                {answer.confidence !== null && (
                    <div className="flex flex-col gap-1">
                        <Confidence
                            value={Math.round(answer.confidence * 100)}
                            className="max-w-[260px]"
                        />
                        <span className="cc-caption">
                            {t('An answer is sent from :percent% sure.', {
                                percent: Math.round(answer.minConfidence * 100),
                            })}
                        </span>
                    </div>
                )}
                <Reasoning text={answer.reasoning} />
                {answer.gaps && (
                    <p className="flex gap-2.5 text-[14px] leading-[1.55] text-cc-muted">
                        <CircleHelp className="mt-0.5 size-4 shrink-0 text-cc-pending-fg" />
                        <span>
                            <span className="font-semibold text-cc-ink">
                                {t('Not in the knowledge base yet')}:{' '}
                            </span>
                            {answer.gaps}
                        </span>
                    </p>
                )}
                {!inThread && answer.rating && answer.ratingLabel && (
                    <div className="flex flex-col gap-1.5">
                        <span className="flex flex-wrap items-center gap-2 text-[13px] text-cc-subtle">
                            <RatingTag
                                rating={answer.rating}
                                label={answer.ratingLabel}
                            />
                            {answer.ratedAt &&
                                t('Rated :date', {
                                    date: formatDate(answer.ratedAt),
                                })}
                        </span>
                        {answer.ratingNote && (
                            <p className="text-[14px] leading-[1.55] text-cc-muted">
                                “{answer.ratingNote}”
                            </p>
                        )}
                    </div>
                )}
            </Block>

            {answer.citations.length > 0 && (
                <Block title={t('Based on')}>
                    <Sources sources={answer.citations} />
                </Block>
            )}
            {answer.leftOut !== null && answer.leftOut.length > 0 && (
                <Block title={t('Found, but not used')}>
                    <Sources sources={answer.leftOut} />
                </Block>
            )}
        </>
    );
}

function DocumentDetails({
    document,
}: {
    document: NonNullable<Details['document']>;
}) {
    const t = useTranslations();

    return (
        <>
            {document.misfit && (
                <MisfitNotice
                    misfit={document.misfit}
                    conflicts={document.conflicts.length}
                />
            )}
            <Block title={t('What was found')}>
                {document.summary && (
                    <p className="text-[14px] leading-[1.6] whitespace-pre-line">
                        {document.summary}
                    </p>
                )}
                <Facts
                    items={[
                        [
                            t('Pages'),
                            document.pages !== null
                                ? String(document.pages)
                                : null,
                        ],
                        [t('Sections'), String(document.sections)],
                        [t('Facts'), String(document.facts)],
                    ]}
                />
            </Block>
            {document.conflicts.length > 0 && (
                <Block title={t('Contradictions')}>
                    <ul className="flex flex-col gap-3">
                        {document.conflicts.map((conflict) => (
                            <li
                                key={conflict.id}
                                className="flex flex-col gap-1.5 rounded-xl border border-cc-border p-4 text-[14px] leading-[1.5]"
                            >
                                <span className="font-medium">
                                    {conflict.statement}
                                </span>
                                {conflict.existing && (
                                    <span className="border-l-2 border-cc-accent pl-3 text-[13px] text-cc-muted">
                                        {t('The knowledge base says')}:{' '}
                                        {conflict.existing}
                                    </span>
                                )}
                                {conflict.explanation && (
                                    <span className="text-[13px] text-cc-muted">
                                        {conflict.explanation}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </Block>
            )}
        </>
    );
}

function Reply({ reply }: { reply: NonNullable<Details['reply']> }) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    return (
        <Block title={t('Reply by email')}>
            <div className="flex flex-wrap items-center gap-2">
                <Tag
                    kind={
                        reply.status === 'sent'
                            ? 'decision'
                            : reply.status === 'failed'
                              ? 'action'
                              : 'pending'
                    }
                    label={reply.statusLabel}
                />
                <span className="cc-caption">
                    {[
                        reply.recipients.length > 0 &&
                            t('to :recipients', {
                                recipients: reply.recipients.join(', '),
                            }),
                        reply.sentAt &&
                            formatDate(reply.sentAt, {
                                dateStyle: 'medium',
                                timeStyle: 'short',
                            }),
                        reply.skipReason,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </div>
            {reply.error && (
                <p className="text-[13px] text-cc-action-fg">{reply.error}</p>
            )}
            <details>
                <summary className="flex min-h-10 w-fit cursor-pointer items-center text-[13px] font-semibold text-cc-muted hover:text-cc-ink">
                    {t('Show the email')}
                </summary>
                <p className="mt-1 rounded-xl border border-cc-border bg-cc-bg px-4 py-3 text-[13px] leading-[1.6] break-words whitespace-pre-line">
                    {reply.text}
                </p>
            </details>
        </Block>
    );
}

/** The model calls, with the way to their log: super-admins only get these. */
function Calls({ calls }: { calls: Details['calls'] }) {
    const t = useTranslations();
    const { locale } = usePage<LocalizationProps>().props;

    return (
        <Block title={t('AI calls')}>
            <ul className="flex flex-col divide-y divide-cc-border rounded-xl border border-cc-border">
                {calls.map((call) => (
                    <li
                        key={`${call.step}:${call.model}`}
                        className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-2.5 text-[13px]"
                    >
                        <span className="flex flex-wrap items-baseline gap-x-2">
                            <span className="font-semibold">{call.label}</span>
                            <span className="text-cc-subtle">{call.model}</span>
                            {call.calls > 1 && (
                                <span className="text-cc-subtle">
                                    {t(':count times', { count: call.calls })}
                                </span>
                            )}
                            {call.failed > 0 && (
                                <span className="text-cc-action-fg">
                                    {t(':count failed', {
                                        count: call.failed,
                                    })}
                                </span>
                            )}
                        </span>
                        <span className="flex flex-wrap gap-x-3 text-cc-muted tabular-nums">
                            {call.latencyMs !== null && (
                                <span>{formatLatency(call.latencyMs)}</span>
                            )}
                            <span>
                                {t(':in tokens in, :out out', {
                                    in: call.inputTokens.toLocaleString(locale),
                                    out: call.outputTokens.toLocaleString(
                                        locale,
                                    ),
                                })}
                            </span>
                            <span>{formatCost(call.costMicros)}</span>
                            {call.id !== null && (
                                <Link
                                    href={aiCalls.show(call.id)}
                                    className="font-semibold text-cc-ink underline underline-offset-4"
                                >
                                    {t('Prompt and output')}
                                </Link>
                            )}
                        </span>
                    </li>
                ))}
            </ul>
        </Block>
    );
}

/** Why the model decided so, in its own words. */
function Reasoning({ text }: { text: string | null }) {
    const t = useTranslations();

    if (!text) {
        return null;
    }

    return (
        <div className="flex gap-2.5 rounded-xl bg-cc-raised px-4 py-3 text-[14px] leading-[1.55]">
            <Sparkles className="mt-0.5 size-4 shrink-0 text-cc-accent-deep" />
            <div className="flex flex-col gap-0.5">
                <span className="text-[13px] font-semibold">
                    {t('Reasoning')}
                </span>
                <span className="text-cc-muted">{text}</span>
            </div>
        </div>
    );
}

/** A conflict says what it contradicts by itself; a known one does here. */
function KnownAs({ statement }: { statement: InterpretedStatement }) {
    const t = useTranslations();

    if (statement.verdict !== 'duplicate' || !statement.existingStatement) {
        return null;
    }

    return (
        <div className="flex flex-col gap-1.5 text-[13px] leading-[1.5] text-cc-muted">
            <span>
                {t('Known as: “:statement”', {
                    statement: statement.existingStatement,
                })}
            </span>
            {statement.existingSource && (
                <SourceLink
                    source={statement.existingSource}
                    className="self-start"
                />
            )}
        </div>
    );
}

function Review({ statement }: { statement: InterpretedStatement }) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const said =
        statement.review === 'pending'
            ? t('Waiting for approval')
            : statement.review === 'approved'
              ? t('Approved by :name', { name: statement.reviewedBy ?? '' })
              : statement.review === 'rejected'
                ? statement.bySender
                    ? t('Taken back by the sender')
                    : t('Rejected by :name', {
                          name: statement.reviewedBy ?? '',
                      })
                : null;

    if (said === null) {
        return null;
    }

    return (
        <p className="cc-caption">
            {[
                said,
                statement.reviewedAt &&
                    formatDate(statement.reviewedAt, {
                        dateStyle: 'medium',
                        timeStyle: 'short',
                    }),
            ]
                .filter(Boolean)
                .join(' · ')}
        </p>
    );
}

function Sources({ sources }: { sources: InterpretationSource[] }) {
    const t = useTranslations();

    return (
        <ul className="flex flex-wrap gap-1.5">
            {sources.map((source, index) => (
                <li key={index} className="max-w-full">
                    {source.type === 'email' ? (
                        <EmailSourceChip
                            subject={source.title || t('(no subject)')}
                            emailId={source.id}
                        />
                    ) : (
                        <SourceChip
                            documentId={source.id}
                            title={source.title}
                            headingPath={source.headingPath}
                            pageFrom={source.page}
                            sectionId={source.sectionId}
                        />
                    )}
                    {source.about && source.about.length > 0 && (
                        <span className="ml-1.5 text-[12px] text-cc-muted">
                            {source.about.join(', ')}
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}

function Facts({ items }: { items: [string, string | null][] }) {
    return (
        <dl className="flex flex-wrap gap-x-6 gap-y-1.5 text-[13px]">
            {items
                .filter(([, value]) => value)
                .map(([label, value]) => (
                    <div key={label} className="flex gap-1.5">
                        <dt className="text-cc-subtle">{label}</dt>
                        <dd className="font-medium">{value}</dd>
                    </div>
                ))}
        </dl>
    );
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-2.5">
            <h3 className="cc-label">{title}</h3>
            {children}
        </section>
    );
}
