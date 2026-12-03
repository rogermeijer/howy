import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import ContributionController from '@/actions/App/Http/Controllers/Knowledge/ContributionController';
import { Pick } from '@/components/knowledge/check/pick';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { Button } from '@/components/ui/button';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import knowledgeRoutes from '@/routes/knowledge';
import documentRoutes from '@/routes/knowledge/documents';
import entityRoutes from '@/routes/knowledge/entities';
import type { CorrectionFact, KnowledgeCorrectionView } from '@/types';

type Props = {
    correction: KnowledgeCorrectionView;
    canManage: boolean;
};

type Choice = 'move' | 'keep' | 'ignore';

/**
 * What someone said knowledge is about after all, where it contradicts what
 * holds where it goes. Howy fills in which side it thinks holds; one button
 * approves the whole, as on every check page.
 */
export default function CorrectionPage({ correction, canManage }: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [seen, setSeen] = useState(correction.seen);
    const [busy, setBusy] = useState(false);

    useAccountUpdates('approvals', ['correction']);
    useAccountUpdates('runs', ['correction']);

    const changed = !busy && seen.correction !== correction.seen.correction;
    const decides = canManage && correction.waits;
    const title = correction.title || t('Correction');

    const options = {
        preserveScroll: true,
        only: ['correction'],
        onStart: () => setBusy(true),
        onSuccess: (page: { props: unknown }) =>
            setSeen((page.props as Props).correction.seen),
        onFinish: () => setBusy(false),
    };

    const choose = (factId: number, choice: Choice) =>
        router.patch(
            ContributionController.correction.url(correction.runId ?? 0),
            { fact_id: factId, choice },
            options,
        );

    const decide = (visit: 'approve' | 'reject') =>
        router.post(
            ContributionController[visit].url(correction.runId ?? 0),
            { seen },
            options,
        );

    return (
        <>
            <Head title={title} />

            <div className="mx-auto flex w-full max-w-[1120px] flex-col gap-9">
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
                    <div className="flex flex-col gap-1.5">
                        <h1 className="cc-title break-words">{title}</h1>
                        <p className="cc-body text-cc-subtle">
                            {[
                                correction.by &&
                                    t('Corrected by :name', {
                                        name: correction.by,
                                    }),
                                correction.at &&
                                    formatDate(correction.at, {
                                        dateStyle: 'medium',
                                        timeStyle: 'short',
                                    }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                    <Move correction={correction} />
                </header>

                {changed && correction.waits && (
                    <section
                        role="status"
                        className="flex flex-col gap-3 rounded-2xl bg-cc-action-bg p-5 text-cc-action-fg"
                    >
                        <h2 className="text-[17px] font-bold text-cc-ink">
                            {t('Something changed since you opened this page')}
                        </h2>
                        <Button
                            variant="outline"
                            className="h-11 self-start bg-cc-panel"
                            onClick={() => setSeen(correction.seen)}
                        >
                            {t('I have looked it over')}
                        </Button>
                    </section>
                )}

                {correction.judging && (
                    <p className="rounded-2xl bg-cc-pending-bg px-5 py-4 text-[14px] leading-[1.55] text-cc-pending-fg">
                        {t(
                            'Howy is holding it against what is known there. Until that is done it stays as it was.',
                        )}
                    </p>
                )}

                {correction.conflicts.length > 0 && (
                    <section className="flex flex-col gap-3.5">
                        <div className="flex flex-col gap-1">
                            <h2 className="text-[22px] leading-[1.25] font-bold tracking-[-0.03em]">
                                {t('What holds')}
                            </h2>
                            <p className="cc-caption">
                                {correction.waits
                                    ? t(
                                          'Where it goes, this contradicts what holds there. Choose which one holds; what goes without contradiction is not asked.',
                                      )
                                    : t('What was chosen.')}
                            </p>
                        </div>
                        {correction.conflicts.map((conflict) => (
                            <ConflictRow
                                key={conflict.factId}
                                conflict={conflict}
                                restore={correction.answer === 'restore'}
                                disabled={!decides || busy || changed}
                                onChoose={(choice) =>
                                    choose(conflict.factId, choice)
                                }
                            />
                        ))}
                    </section>
                )}

                {!correction.waits && !correction.judging && (
                    <p className="cc-panel p-5 text-[15px] leading-[1.55] sm:p-6">
                        {[
                            correction.status === 'applied'
                                ? t('Approved')
                                : t('It stayed as it was'),
                            correction.decidedBy,
                            correction.decidedAt &&
                                formatDate(correction.decidedAt, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                )}

                {correction.waits && (
                    <div className="sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-2xl border border-cc-border-strong bg-cc-panel p-4 shadow-lg sm:px-5">
                        <span className="min-w-0 flex-[1_1_320px] text-[16px] leading-[1.4] font-bold">
                            {!canManage
                                ? t('An administrator decides on this.')
                                : changed
                                  ? t('Look over what changed first')
                                  : correction.open === 1
                                    ? t(
                                          'Choose what holds for the conflict first.',
                                      )
                                    : correction.open > 1
                                      ? t(
                                            'Choose what holds for :count conflicts first.',
                                            { count: correction.open },
                                        )
                                      : t('Approve, and it changes as chosen.')}
                        </span>
                        {canManage && (
                            <span className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    className="h-11"
                                    disabled={busy}
                                    onClick={() => decide('reject')}
                                >
                                    {t('Keep it as it was')}
                                </Button>
                                <Button
                                    className="h-11"
                                    disabled={
                                        busy || changed || correction.open > 0
                                    }
                                    onClick={() => decide('approve')}
                                >
                                    {t('Approve')}
                                </Button>
                            </span>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

/** What goes where: from the one it was taken to be about, to where it goes now. */
function Move({ correction }: { correction: KnowledgeCorrectionView }) {
    const t = useTranslations();
    const { what, from, to } = correction;
    const where =
        correction.answer === 'restore'
            ? t('Counts again')
            : to
              ? to.name
              : t('The whole organisation');

    return (
        <div className="cc-panel flex flex-col gap-3 p-5 sm:p-6">
            <span className="cc-label">
                {what.kind === 'document' ? t('Document') : t('Fact')}
            </span>
            <p className="text-[17px] leading-[1.45] font-semibold break-words">
                {what.documentId !== null ? (
                    <Link
                        href={documentRoutes.show(what.documentId)}
                        className="hover:underline"
                    >
                        {what.title}
                    </Link>
                ) : (
                    what.title
                )}
            </p>
            <p className="flex flex-wrap items-center gap-2 text-[14px] leading-[1.5]">
                {from ? (
                    <Link
                        href={entityRoutes.show(from.id)}
                        className="font-semibold line-through decoration-cc-subtle"
                    >
                        {from.name}
                    </Link>
                ) : (
                    <span className="font-semibold">{t('Ignored')}</span>
                )}
                <ArrowRight className="size-4 text-cc-subtle" />
                {to ? (
                    <Link
                        href={entityRoutes.show(to.id)}
                        className="font-semibold"
                    >
                        {where}
                    </Link>
                ) : (
                    <span className="font-semibold">{where}</span>
                )}
                {correction.facts > 0 && (
                    <span className="cc-caption">
                        {correction.facts === 1
                            ? t('1 fact goes along')
                            : t(':count facts go along', {
                                  count: correction.facts,
                              })}
                    </span>
                )}
            </p>
        </div>
    );
}

/** One fact that contradicts what holds where it goes. */
function ConflictRow({
    conflict,
    restore,
    disabled,
    onChoose,
}: {
    conflict: KnowledgeCorrectionView['conflicts'][number];
    restore: boolean;
    disabled: boolean;
    onChoose: (choice: Choice) => void;
}) {
    const t = useTranslations();
    const { choice, suggestion } = conflict;
    const decision = choice ?? suggestion;

    return (
        <article
            className={cn(
                'flex flex-col gap-3 rounded-2xl border-[1.5px] bg-cc-panel p-4 sm:p-5',
                decision === null ? 'border-cc-ink' : 'border-cc-border',
            )}
        >
            <div className="grid gap-2.5 sm:grid-cols-2">
                <Side
                    label={restore ? t('Put back') : t('Moves')}
                    fact={conflict.fact}
                />
                {conflict.known ? (
                    <Side label={t('What holds there')} fact={conflict.known} />
                ) : (
                    <p className="cc-caption self-center">
                        {t(
                            'Howy could not hold it against what is known there. Choose yourself.',
                        )}
                    </p>
                )}
            </div>
            {conflict.explanation && (
                <p className="text-[14px] leading-[1.55] text-cc-muted">
                    {conflict.explanation}
                </p>
            )}
            <div
                role="group"
                aria-label={t('What holds?')}
                className="flex flex-wrap gap-2"
            >
                <Pick
                    picked={choice === 'move'}
                    suggested={choice === null && suggestion === 'move'}
                    disabled={disabled}
                    onPick={() => onChoose('move')}
                >
                    {conflict.known
                        ? t('It holds; the known one expires')
                        : t('It goes')}
                </Pick>
                <Pick
                    picked={choice === 'keep'}
                    suggested={choice === null && suggestion === 'keep'}
                    disabled={disabled}
                    onPick={() => onChoose('keep')}
                >
                    {restore
                        ? t('It stays ignored')
                        : t('It stays where it was')}
                </Pick>
                {!restore && (
                    <Pick
                        picked={choice === 'ignore'}
                        suggested={false}
                        disabled={disabled}
                        onPick={() => onChoose('ignore')}
                    >
                        {t('Does not belong here')}
                    </Pick>
                )}
            </div>
        </article>
    );
}

function Side({ label, fact }: { label: string; fact: CorrectionFact | null }) {
    const t = useTranslations();

    return (
        <div className="flex min-w-0 flex-col items-start gap-2 rounded-xl bg-cc-bg p-4">
            <span className="text-[12px] font-semibold text-cc-subtle">
                {label}
            </span>
            <span className="text-[15px] leading-[1.45] font-semibold break-words">
                {fact?.statement ?? t('This fact is gone.')}
            </span>
            {fact && (
                <>
                    <AboutTags about={fact.about} showCompany />
                    {fact.from && (
                        <span className="cc-caption">
                            {fact.documentId !== null ? (
                                <Link
                                    href={documentRoutes.show(fact.documentId)}
                                    className="hover:underline"
                                >
                                    {fact.from}
                                </Link>
                            ) : (
                                fact.from
                            )}
                        </span>
                    )}
                </>
            )}
        </div>
    );
}
