import { Form, Head, Link, router } from '@inertiajs/react';
import { Check, FileText, Mail, Paperclip } from 'lucide-react';
import { useState } from 'react';
import ContributionController from '@/actions/App/Http/Controllers/Knowledge/ContributionController';
import EmailStatementController from '@/actions/App/Http/Controllers/EmailStatementController';
import { WithHowy } from '@/components/brand/howy-name';
import { ClaimRow } from '@/components/knowledge/check/claim-row';
import { ConflictCard } from '@/components/knowledge/check/conflict-card';
import { DocumentPart } from '@/components/knowledge/check/document-part';
import { KnownSource } from '@/components/knowledge/check/known-source';
import { Pick } from '@/components/knowledge/check/pick';
import type { QuestionAnswer } from '@/components/knowledge/check/question-card';
import { QuestionCard } from '@/components/knowledge/check/question-card';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import activity from '@/routes/activity';
import emailRoutes from '@/routes/emails';
import knowledgeRoutes from '@/routes/knowledge';
import contributionRoutes from '@/routes/knowledge/contributions';
import documentRoutes from '@/routes/knowledge/documents';
import type {
    Contribution,
    ContributionItem,
    ContributionRequest,
} from '@/types';

type Props = {
    contribution: Contribution;
    canManage: boolean;
};

type Choices = Record<string, 'new' | 'keep' | 'add' | 'omit' | null>;

/**
 * What one mail or upload brought, checked on one page: what contradicts what
 * is known, what is added, and one button that approves the whole. Howy fills
 * in what it thinks; someone only changes what is not right.
 */
export default function ContributionPage({ contribution, canManage }: Props) {
    const t = useTranslations();
    const [seen, setSeen] = useState(contribution.seen);
    const [busy, setBusy] = useState(false);
    const [asking, setAsking] = useState<'approve' | 'reject' | null>(null);

    // What comes along later, or is decided elsewhere, shows as it happens.
    // It is not approved by someone who did not look at it.
    useAccountUpdates('approvals', ['contribution']);
    useAccountUpdates('runs', ['contribution']);

    const changed = busy ? [] : changedParts(seen, contribution, t);
    const { counts } = contribution;
    const decides = canManage && contribution.waits;
    // Nothing is chosen on top of what was not looked at.
    const locked = busy || changed.length > 0;

    const send = (
        visit: 'choose' | 'answer' | 'approve' | 'reject',
        data: Record<string, unknown>,
        mentionId = 0,
    ) => {
        const options = {
            preserveScroll: true,
            only: ['contribution', 'knowledge'],
            onStart: () => setBusy(true),
            onSuccess: (page: { props: unknown }) =>
                setSeen((page.props as Props).contribution.seen),
            onFinish: () => {
                setBusy(false);
                setAsking(null);
            },
        };
        const url =
            visit === 'answer'
                ? ContributionController.answer.url([
                      contribution.runId,
                      mentionId,
                  ])
                : ContributionController[visit].url(contribution.runId);

        if (visit === 'choose' || visit === 'answer') {
            router.patch(url, { seen, ...data } as never, options);
        } else {
            router.post(url, { seen, ...data } as never, options);
        }
    };

    const choose = (choices: Choices) =>
        send('choose', {
            choices: Object.entries(choices).map(([key, choice]) => ({
                key,
                choice,
            })),
        });

    const answer = (mentionId: number, given: QuestionAnswer) =>
        send('answer', given, mentionId);

    const misfits = contribution.documents.filter(
        (document) => document.misfit?.verdict === 'misfit' && !document.forced,
    );
    const textKeys = (contribution.text?.facts ?? []).filter(
        (fact) => !fact.forced,
    );
    const allTextOut =
        textKeys.length > 0 && textKeys.every((fact) => fact.leftOut);

    return (
        <>
            <Head title={contribution.title || t('(no subject)')} />

            <div className="mx-auto flex w-full max-w-[1120px] flex-col gap-9">
                <Intro contribution={contribution} canManage={canManage} />

                {changed.length > 0 && contribution.waits && (
                    <section
                        role="status"
                        className="flex flex-col gap-3 rounded-2xl bg-cc-action-bg p-5 text-cc-action-fg"
                    >
                        <h2 className="text-[17px] font-bold text-cc-ink">
                            {t('Something changed since you opened this page')}
                        </h2>
                        <ul className="flex list-disc flex-col gap-1 pl-5 text-[14px] leading-[1.55]">
                            {changed.map((part) => (
                                <li key={part}>{part}</li>
                            ))}
                        </ul>
                        <Button
                            variant="outline"
                            className="h-11 self-start bg-cc-panel"
                            onClick={() => setSeen(contribution.seen)}
                        >
                            {t('I have looked it over')}
                        </Button>
                    </section>
                )}

                {contribution.requests.length > 0 && (
                    <Requests
                        requests={contribution.requests}
                        canManage={canManage}
                    />
                )}

                {contribution.waits && contribution.questions.length > 0 && (
                    <Part
                        title={
                            contribution.find
                                ? t('Is this also about it?')
                                : t('What is this about?')
                        }
                        caption={
                            contribution.find
                                ? t(
                                      'This is in the knowledge base already. It changes only when you approve.',
                                  )
                                : counts.openQuestions > 0
                                  ? t(
                                        'This decides what contradicts what, and who finds it later. Where Howy has no idea, choose.',
                                    )
                                  : t(
                                        'This decides what contradicts what, and who finds it later.',
                                    )
                        }
                    >
                        {contribution.questions.map((question) => (
                            <QuestionCard
                                key={question.id}
                                question={question}
                                types={contribution.entityTypes}
                                canManage={decides}
                                busy={locked}
                                onAnswer={(given) => answer(question.id, given)}
                            />
                        ))}
                    </Part>
                )}

                {misfits.length > 0 && (
                    <Part
                        title={t('Does this belong here?')}
                        caption={t(
                            'What it is about decides the rest: left out, nothing of it counts.',
                        )}
                    >
                        {misfits.map((document) => (
                            <div
                                key={document.versionId}
                                className="flex flex-col gap-3 rounded-2xl border-[1.5px] border-cc-border bg-cc-panel p-5"
                            >
                                <h3 className="text-[17px] font-bold break-words">
                                    {document.title}
                                </h3>
                                {document.misfit?.reason && (
                                    <p className="text-[14px] leading-[1.6] text-cc-muted">
                                        {document.misfit.reason}
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    <Pick
                                        picked={!document.leftOut}
                                        suggested={false}
                                        disabled={!decides || locked}
                                        onPick={() =>
                                            choose({
                                                [`d${document.versionId}`]:
                                                    'add',
                                            })
                                        }
                                    >
                                        {t('It belongs here')}
                                    </Pick>
                                    <Pick
                                        picked={false}
                                        suggested={document.leftOut}
                                        disabled={!decides || locked}
                                        onPick={() =>
                                            choose({
                                                [`d${document.versionId}`]:
                                                    null,
                                            })
                                        }
                                    >
                                        {t('It does not belong here')}
                                    </Pick>
                                </div>
                            </div>
                        ))}
                    </Part>
                )}

                {contribution.waits && !contribution.find && (
                    <Part
                        title={t('What holds?')}
                        caption={
                            contribution.conflicts.length === 0
                                ? t('Nothing contradicts what is known.')
                                : counts.open > 0
                                  ? t(
                                        'This contradicts what is known. Where Howy cannot tell what holds, choose.',
                                    )
                                  : contribution.conflicts.some(
                                          (conflict) =>
                                              conflict.choice === null,
                                      )
                                    ? t(
                                          'This contradicts what is known. Howy filled in what most likely holds.',
                                      )
                                    : t('This contradicts what is known.')
                        }
                    >
                        {contribution.conflicts.map((conflict) => (
                            <ConflictCard
                                key={conflict.knownId}
                                conflict={conflict}
                                canManage={decides}
                                busy={locked}
                                onChoose={(choice) =>
                                    choose({ [`k${conflict.knownId}`]: choice })
                                }
                            />
                        ))}
                    </Part>
                )}

                {contribution.waits && !contribution.find && (
                    <Part
                        title={t('What is added?')}
                        caption={t(
                            'Everything goes in, but for what is struck through. Nothing has to be approved one by one.',
                        )}
                    >
                        {contribution.text &&
                            (contribution.text.facts.length > 0 ||
                                contribution.text.known.length > 0) && (
                                <section className="cc-panel flex flex-col gap-3 p-5 sm:p-6">
                                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                        <h3 className="text-[17px] font-bold">
                                            {t('From the email')}
                                        </h3>
                                        {decides && textKeys.length > 1 && (
                                            <button
                                                type="button"
                                                disabled={locked}
                                                onClick={() =>
                                                    choose(
                                                        Object.fromEntries(
                                                            textKeys.map(
                                                                (fact) => [
                                                                    fact.key,
                                                                    allTextOut
                                                                        ? 'add'
                                                                        : 'omit',
                                                                ],
                                                            ),
                                                        ),
                                                    )
                                                }
                                                className="min-h-11 cursor-pointer rounded-full border-[1.5px] border-cc-border-strong bg-cc-panel px-4 text-[13px] font-semibold hover:border-cc-ink disabled:cursor-default"
                                            >
                                                {allTextOut
                                                    ? t('Put it all back')
                                                    : t('Leave it all out')}
                                            </button>
                                        )}
                                    </div>
                                    <ul className="flex flex-col gap-2">
                                        {contribution.text.facts.map((fact) => (
                                            <ClaimRow
                                                key={fact.key}
                                                claim={fact}
                                                canManage={decides}
                                                busy={locked}
                                                onChoose={(choice) =>
                                                    choose({
                                                        [fact.key]: choice,
                                                    })
                                                }
                                            />
                                        ))}
                                    </ul>
                                    {contribution.text.known.length > 0 && (
                                        <details className="rounded-xl border border-cc-border px-4 py-2">
                                            <summary className="flex min-h-11 cursor-pointer items-center text-[14px] font-semibold">
                                                {t('Already known (:count)', {
                                                    count: contribution.text
                                                        .known.length,
                                                })}
                                            </summary>
                                            <ul className="flex flex-col gap-1.5 pb-2">
                                                {contribution.text.known.map(
                                                    (fact) => (
                                                        <li
                                                            key={fact.statement}
                                                            className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg bg-cc-bg px-3 py-2 text-[14px]"
                                                        >
                                                            <span>
                                                                {fact.statement}
                                                            </span>
                                                            {fact.existing && (
                                                                <KnownSource
                                                                    existing={
                                                                        fact.existing
                                                                    }
                                                                />
                                                            )}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </details>
                                    )}
                                </section>
                            )}
                        {contribution.documents.map((document) => (
                            <DocumentPart
                                key={document.versionId}
                                document={document}
                                canManage={decides}
                                busy={locked}
                                onChoose={(key, choice) =>
                                    choose({ [key]: choice })
                                }
                            />
                        ))}
                    </Part>
                )}

                {contribution.decided.length > 0 && (
                    <Decided contribution={contribution} />
                )}

                {contribution.waits && (
                    <Bar
                        contribution={contribution}
                        canManage={canManage}
                        blocked={
                            locked || counts.open > 0 || contribution.judging
                        }
                        changed={changed.length > 0}
                        onApprove={() =>
                            counts.documentsOut > 0
                                ? setAsking('approve')
                                : send('approve', {})
                        }
                        onReject={() => setAsking('reject')}
                    />
                )}
            </div>

            <Dialog
                open={asking !== null}
                onOpenChange={(open) => !open && setAsking(null)}
            >
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[480px]">
                    <DialogTitle className="cc-subtitle">
                        {asking === 'approve'
                            ? counts.documentsOut === 1
                                ? t('Leave out the document?')
                                : t('Leave out :count documents?', {
                                      count: counts.documentsOut,
                                  })
                            : t('Keep it all out?')}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        {asking === 'approve'
                            ? t(
                                  'The rest is approved. What is left out as a whole is removed, and that cannot be undone. Sent again, it is recognised.',
                              )
                            : t(
                                  'Nothing of this goes into the knowledge base, and its documents are removed. Sent again, they are recognised.',
                              )}
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-11">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            className="h-11"
                            disabled={busy}
                            onClick={() =>
                                asking === 'approve'
                                    ? send('approve', { confirmed: true })
                                    : send('reject', {})
                            }
                        >
                            {asking === 'approve'
                                ? t('Yes, approve without it')
                                : t('Yes, keep it all out')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Which parts are not as they were when someone looked at them. */
function changedParts(
    seen: Record<string, string>,
    contribution: Contribution,
    t: ReturnType<typeof useTranslations>,
): string[] {
    const keys = new Set([
        ...Object.keys(seen),
        ...Object.keys(contribution.seen),
    ]);

    return [...keys]
        .filter((key) => seen[key] !== contribution.seen[key])
        .map((key) => {
            if (key === 'text') {
                return t('What the email says');
            }

            if (key === 'questions') {
                return t('What it is about');
            }

            if (key === 'conflicts') {
                return t('What contradicts what is known');
            }

            return (
                contribution.documents.find(
                    (document) => `d${document.versionId}` === key,
                )?.title ?? t('A document')
            );
        });
}

function Part({
    title,
    caption,
    children,
}: {
    title: string;
    caption: string;
    children: React.ReactNode;
}) {
    return (
        <section className="flex flex-col gap-3.5">
            <div className="flex flex-col gap-1">
                <h2 className="text-[22px] leading-[1.25] font-bold tracking-[-0.03em]">
                    {title}
                </h2>
                <p className="cc-caption">{caption}</p>
            </div>
            {children}
        </section>
    );
}

/** What came in, from whom, and where each part of it stands. */
function Intro({
    contribution,
    canManage,
}: {
    contribution: Contribution;
    canManage: boolean;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [open, setOpen] = useState(false);
    const { mail, upload } = contribution;
    const at = mail?.receivedAt ?? upload?.at;
    const title = contribution.title || t('(no subject)');

    return (
        <header className="flex flex-col gap-4">
            <div className="cc-caption flex flex-wrap items-center gap-2">
                <Link
                    href={knowledge()}
                    className="text-cc-subtle transition-colors hover:text-cc-ink"
                >
                    {t('Knowledge base')}
                </Link>
                {canManage && (
                    <>
                        <span>/</span>
                        <Link
                            href={knowledgeRoutes.approvals()}
                            className="text-cc-subtle transition-colors hover:text-cc-ink"
                        >
                            {t('Ready for approval')}
                        </Link>
                    </>
                )}
                <span>/</span>
                <span className="font-medium text-cc-ink">{title}</span>
            </div>
            <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
                <div className="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
                    <h1 className="cc-title break-words">{title}</h1>
                    <div className="cc-body text-cc-subtle">
                        {[
                            contribution.find
                                ? t('Found in what is known already')
                                : mail
                                  ? t('Email from :name', {
                                        name: mail.from ?? t('unknown'),
                                    })
                                  : t('Uploaded by :name', {
                                        name: upload?.by ?? t('unknown'),
                                    }),
                            at &&
                                formatDate(at, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                        {contribution.waits && canManage && (
                            <>
                                {'. '}
                                <WithHowy
                                    text={t(
                                        'What is green, Howy suggests. Click something else where it is not right.',
                                    )}
                                />
                            </>
                        )}
                    </div>
                </div>
                {mail && (
                    <div className="flex flex-wrap gap-2">
                        {mail.text && (
                            <Button
                                variant="outline"
                                className="h-11 bg-cc-panel"
                                aria-expanded={open}
                                onClick={() => setOpen((current) => !current)}
                            >
                                {open
                                    ? t('Hide the email')
                                    : t('Show the email')}
                            </Button>
                        )}
                        <Button
                            variant="outline"
                            className="h-11 bg-cc-panel"
                            asChild
                        >
                            <Link href={emailRoutes.show(mail.emailId)}>
                                {t('Open the thread')}
                            </Link>
                        </Button>
                    </div>
                )}
            </div>
            {open && mail?.text && (
                <p className="cc-panel max-h-[480px] overflow-y-auto p-5 text-[15px] leading-[1.65] break-words whitespace-pre-line">
                    {mail.text}
                </p>
            )}
            {contribution.brought.length > 0 && (
                <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    {contribution.brought.map((item, index) => (
                        <Brought
                            key={index}
                            item={item}
                            canManage={canManage}
                        />
                    ))}
                </ul>
            )}
        </header>
    );
}

function Brought({
    item,
    canManage,
}: {
    item: ContributionItem;
    canManage: boolean;
}) {
    const t = useTranslations();
    const Icon =
        item.kind === 'text'
            ? Mail
            : item.kind === 'document'
              ? FileText
              : Paperclip;
    const link =
        'inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold underline underline-offset-4';

    const state: Record<ContributionItem['state'], string> = {
        processing: t('Being processed, follows here by itself'),
        waiting:
            item.facts === 1
                ? t('1 fact')
                : t(':count facts', { count: item.facts ?? 0 }),
        failed: t('Could not be processed'),
        done: t('Nothing of it waits'),
        approved: t('In the knowledge base'),
        rejected: t('Kept out'),
        known: t('Already known. This email is one more source of it.'),
        elsewhere: t('Waits with another email:'),
        left_out: item.label ?? t('Left out'),
    };

    return (
        <li className="flex min-w-0 flex-col gap-0.5 rounded-xl border border-cc-border bg-cc-panel px-4 py-3">
            <span className="flex items-start gap-2 text-[14px] font-semibold">
                <Icon className="mt-0.5 size-4 shrink-0 text-cc-subtle" />
                <span className="min-w-0 break-words">
                    {item.title ?? t('What the email says')}
                </span>
            </span>
            <span
                className={cn(
                    'text-[13px] leading-[1.5]',
                    item.state === 'processing'
                        ? 'text-cc-question-fg'
                        : item.state === 'failed'
                          ? 'text-cc-pending-fg'
                          : 'text-cc-muted',
                )}
            >
                {state[item.state]}
            </span>
            {item.reason &&
                (item.state === 'failed' || item.state === 'left_out') && (
                    <span className="text-[13px] leading-[1.5] text-cc-muted">
                        {item.reason}
                    </span>
                )}
            {item.elsewhere && (
                <Link
                    href={contributionRoutes.show(item.elsewhere.runId)}
                    className={link}
                >
                    {item.elsewhere.title || t('(no subject)')}
                </Link>
            )}
            {item.documentId &&
                (item.state === 'approved' || item.state === 'known') && (
                    <Link
                        href={documentRoutes.show(item.documentId)}
                        className={link}
                    >
                        {t('Open document')}
                    </Link>
                )}
            {canManage &&
                item.kind === 'attachment' &&
                item.state === 'left_out' &&
                item.canAdd &&
                item.emailId !== undefined && (
                    <Form
                        {...emailRoutes.attachments.store.form([
                            item.emailId,
                            item.position ?? 0,
                        ])}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <button
                                type="submit"
                                disabled={processing}
                                className={link}
                            >
                                {t('Process it anyway')}
                            </button>
                        )}
                    </Form>
                )}
            {canManage &&
                item.kind === 'document' &&
                item.state === 'failed' && (
                    <span className="flex flex-wrap gap-x-4">
                        <Form
                            {...activity.rerun.form(item.runId ?? 0)}
                            options={{ preserveScroll: true }}
                        >
                            <button type="submit" className={link}>
                                {t('Try again')}
                            </button>
                        </Form>
                        <Form
                            {...documentRoutes.versions.reject.form([
                                item.documentId ?? 0,
                                item.versionId ?? 0,
                            ])}
                            options={{ preserveScroll: true }}
                        >
                            <button type="submit" className={link}>
                                {t('Leave out')}
                            </button>
                        </Form>
                    </span>
                )}
        </li>
    );
}

/** What the sender asked to change, for an administrator to deal with. */
function Requests({
    requests,
    canManage,
}: {
    requests: ContributionRequest[];
    canManage: boolean;
}) {
    const t = useTranslations();

    return (
        <Part
            title={t('What the sender asked')}
            caption={t(
                'About something Howy took from their email. Deal with it, then mark it as done.',
            )}
        >
            {requests.map((request) => (
                <div
                    key={request.id}
                    className="flex flex-col gap-2 rounded-2xl border-[1.5px] border-cc-border bg-cc-panel p-5"
                >
                    <p className="text-[15px] leading-[1.5] font-medium">
                        {request.statement}
                    </p>
                    <p className="text-[14px] leading-[1.55] text-cc-question-fg">
                        {request.choice === 'withdraw'
                            ? t('The sender asks to take this out.')
                            : t('The sender says this is not right:')}
                        {request.correction && ` “${request.correction}”`}
                    </p>
                    {canManage && (
                        <Form
                            {...EmailStatementController.handled.form({
                                email: request.emailId,
                                statement: request.id,
                            })}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    className="h-11"
                                    disabled={processing}
                                >
                                    <Check />
                                    {t('Mark as done')}
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
            ))}
        </Part>
    );
}

/** What was decided, and by whom. */
function Decided({ contribution }: { contribution: Contribution }) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const resolutions: Record<string, string> = {
        approved: t('Approved'),
        rejected: t('Kept out'),
        mixed: t('Approved in part'),
        withdrawn: t('Withdrawn'),
        handled: t('Handled'),
    };

    return (
        <Part
            title={t('What was decided')}
            caption={
                contribution.waits
                    ? t('What was decided on before. The rest still waits.')
                    : t('Nothing of this waits any more.')
            }
        >
            {contribution.decided.map((item, index) => (
                <section
                    key={index}
                    className="cc-panel flex flex-col gap-2 p-5 sm:p-6"
                >
                    <h3 className="text-[17px] font-bold break-words">
                        {item.documentId ? (
                            <Link
                                href={documentRoutes.show(item.documentId)}
                                className="hover:underline"
                            >
                                {item.title}
                            </Link>
                        ) : (
                            (item.title ?? t('From the email'))
                        )}
                    </h3>
                    <p className="cc-caption">
                        {[
                            resolutions[item.resolution ?? ''],
                            item.by,
                            item.at &&
                                formatDate(item.at, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                    {item.statements.length > 0 && (
                        <ul className="flex flex-col gap-1.5">
                            {item.statements.map((statement) => (
                                <li
                                    key={statement.id}
                                    className={cn(
                                        'rounded-lg bg-cc-bg px-3 py-2 text-[14px] leading-[1.5]',
                                        statement.review === 'rejected' &&
                                            'text-cc-muted line-through',
                                    )}
                                >
                                    {statement.statement}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            ))}
        </Part>
    );
}

/** The one button, and what it comes to. */
function Bar({
    contribution,
    canManage,
    blocked,
    changed,
    onApprove,
    onReject,
}: {
    contribution: Contribution;
    canManage: boolean;
    blocked: boolean;
    changed: boolean;
    onApprove: () => void;
    onReject: () => void;
}) {
    const t = useTranslations();
    const { counts } = contribution;

    const conflicts = counts.open - counts.openQuestions;
    const created = contribution.questions
        .filter((question) => question.answer === 'new')
        .map((question) => question.chosenName ?? question.newName ?? '');

    const summary = [
        created.length > 0
            ? t(':names is added to what is kept track of', {
                  names: created.join(', '),
              })
            : null,
        counts.in === 1
            ? t('1 fact is added')
            : t(':count facts are added', { count: counts.in }),
        counts.replaced === 1
            ? t('1 known fact is replaced')
            : counts.replaced > 1
              ? t(':count known facts are replaced', { count: counts.replaced })
              : null,
        counts.expire > 0 ? t(':count expire', { count: counts.expire }) : null,
    ].filter(Boolean);

    const details = [
        counts.out > 0 ? t(':count stay out', { count: counts.out }) : null,
        counts.documentsOut === 1
            ? t('1 document stays out')
            : counts.documentsOut > 1
              ? t(':count documents stay out', { count: counts.documentsOut })
              : null,
        t('Nothing of it is searched until it is approved.'),
    ].filter(Boolean);

    return (
        <div className="sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-2xl border border-cc-border-strong bg-cc-panel p-4 shadow-lg sm:px-5">
            <div className="flex min-w-0 flex-[1_1_320px] flex-col gap-0.5">
                <span className="text-[16px] leading-[1.4] font-bold">
                    {changed
                        ? t('Look over what changed first')
                        : contribution.judging
                          ? t('Howy judges again what you changed')
                          : counts.openQuestions > 0
                            ? t('Choose what it is about first.')
                            : conflicts === 1
                              ? t('Choose what holds for the conflict first.')
                              : conflicts > 1
                                ? t(
                                      'Choose what holds for :count conflicts first.',
                                      { count: conflicts },
                                  )
                                : summary.join(', ')}
                </span>
                <span
                    className={cn('cc-caption', canManage && 'hidden sm:block')}
                >
                    {canManage
                        ? details.join(' · ')
                        : t(
                              'An administrator approves this. Until then nothing of it is searched.',
                          )}
                </span>
            </div>
            {canManage && (
                <div className="flex w-full gap-2 sm:w-auto">
                    <Button
                        variant="outline"
                        className="h-12 flex-1 bg-cc-panel px-3 text-[13px] sm:flex-none sm:px-5 sm:text-[14px]"
                        disabled={changed}
                        onClick={onReject}
                    >
                        {t('Keep it all out')}
                    </Button>
                    <Button
                        className="h-12 flex-1 px-3 text-[14px] sm:flex-none sm:px-7 sm:text-[15px]"
                        disabled={blocked}
                        onClick={onApprove}
                    >
                        <Check strokeWidth={2.5} />
                        {t('Approve')}
                    </Button>
                </div>
            )}
        </div>
    );
}
