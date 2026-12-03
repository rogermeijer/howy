import { useState } from 'react';
import { KnownSource } from '@/components/knowledge/check/known-source';
import { FactPassage } from '@/components/knowledge/check/passage';
import { pickStyles } from '@/components/knowledge/check/pick';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { ContributionConflict } from '@/types';

/**
 * What contradicts one known fact: both sides next to each other, the one Howy
 * thinks holds in green. Where it cannot tell, someone has to choose.
 */
export function ConflictCard({
    conflict,
    canManage,
    busy,
    onChoose,
}: {
    conflict: ContributionConflict;
    canManage: boolean;
    busy: boolean;
    onChoose: (choice: 'new' | 'keep') => void;
}) {
    const t = useTranslations();
    const [shown, setShown] = useState<number | null>(null);
    const { choice, decision } = conflict;
    const suggestion = choice === null ? conflict.suggestion : null;
    const statements = [
        ...new Set(conflict.claims.map((claim) => claim.statement)),
    ];
    const place = conflict.claims.find(
        (claim) => claim.factId !== null && claim.documentId !== null,
    );

    const side = (value: 'new' | 'keep') => ({
        className: cn(
            'flex min-w-0 flex-col items-stretch gap-2 rounded-xl border-[1.5px] p-4 text-left transition-colors',
            canManage && 'cursor-pointer disabled:cursor-default',
            pickStyles(choice === value, suggestion === value),
        ),
        label:
            choice === value
                ? t('Chosen')
                : suggestion === value
                  ? t('Suggestion')
                  : canManage
                    ? t('Choose this')
                    : '',
    });
    const fresh = side('new');
    const kept = side('keep');

    return (
        <article
            className={cn(
                'flex flex-col gap-3 rounded-2xl border-[1.5px] bg-cc-panel p-4 sm:p-5',
                decision === null ? 'border-cc-ink' : 'border-cc-border',
            )}
        >
            <div
                role="group"
                aria-label={t('What holds?')}
                className="grid gap-2.5 sm:grid-cols-2"
            >
                <button
                    type="button"
                    aria-pressed={decision === 'new'}
                    disabled={!canManage || busy}
                    onClick={() => onChoose('new')}
                    className={fresh.className}
                >
                    <span className="flex flex-wrap justify-between gap-x-3 text-[12px] font-semibold">
                        <span>{t('New fact')}</span>
                        <span>{fresh.label}</span>
                    </span>
                    {statements.map((statement) => (
                        <span
                            key={statement}
                            className="text-[15px] leading-[1.45] font-semibold"
                        >
                            {statement}
                        </span>
                    ))}
                    <span className="text-[12px] leading-[1.5]">
                        {conflict.claims.map((claim) => claim.from).join(', ')}
                    </span>
                </button>
                <button
                    type="button"
                    aria-pressed={decision === 'keep'}
                    disabled={!canManage || busy}
                    onClick={() => onChoose('keep')}
                    className={kept.className}
                >
                    <span className="flex flex-wrap justify-between gap-x-3 text-[12px] font-semibold">
                        <span>
                            {conflict.rival
                                ? t('Also new, from: :source', {
                                      source: conflict.rival,
                                  })
                                : t('The knowledge base')}
                        </span>
                        <span>{kept.label}</span>
                    </span>
                    <span className="text-[15px] leading-[1.45] font-semibold">
                        {conflict.known.statement}
                    </span>
                </button>
            </div>
            <p
                className={cn(
                    'text-[14px] leading-[1.55]',
                    decision === null ? 'text-cc-action-fg' : 'text-cc-muted',
                )}
            >
                {[
                    decision === null
                        ? t('Choose what holds.')
                        : decision === 'new'
                          ? conflict.rival
                              ? t('The other one does not go in.')
                              : t(
                                    'The known fact no longer holds. It stays visible as history.',
                                )
                          : t('The new one does not go in.'),
                    conflict.explanation,
                ]
                    .filter(Boolean)
                    .join(' ')}
            </p>
            <AboutTags about={conflict.claims[0]?.about ?? []} />
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                {conflict.rival === null && (
                    <KnownSource existing={conflict.known} />
                )}
                {place && (
                    <button
                        type="button"
                        aria-expanded={shown !== null}
                        onClick={() =>
                            setShown((current) =>
                                current === null ? place.factId : null,
                            )
                        }
                        className="min-h-11 cursor-pointer text-[13px] font-semibold underline underline-offset-4"
                    >
                        {shown !== null
                            ? t('Hide')
                            : t('Where does it say this?')}
                    </button>
                )}
            </div>
            {shown !== null && place?.documentId && (
                <FactPassage
                    documentId={place.documentId}
                    versionId={null}
                    factId={shown}
                />
            )}
        </article>
    );
}
