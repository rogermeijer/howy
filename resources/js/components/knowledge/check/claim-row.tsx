import { useState } from 'react';
import { KnownSource } from '@/components/knowledge/check/known-source';
import { FactPassage } from '@/components/knowledge/check/passage';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { ContributionClaim } from '@/types';

/**
 * One thing that would be added. It goes in by itself; what is left out is
 * struck through, and says why when that was Howy's idea.
 */
export function ClaimRow({
    claim,
    versionId = null,
    canManage,
    busy,
    onChoose,
}: {
    claim: ContributionClaim;
    versionId?: number | null;
    canManage: boolean;
    busy: boolean;
    onChoose: (choice: 'add' | 'omit' | null) => void;
}) {
    const t = useTranslations();
    const [open, setOpen] = useState(false);
    const suggestedOut = claim.suggestion === 'omit';

    return (
        <li className="flex flex-col gap-2.5 rounded-xl bg-cc-bg py-2 pr-2 pl-4">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <div className="flex min-w-0 flex-[1_1_300px] flex-col gap-1 py-1">
                    <p
                        className={cn(
                            'text-[15px] leading-[1.5] font-medium',
                            claim.leftOut && 'text-cc-muted line-through',
                        )}
                    >
                        {claim.statement}
                    </p>
                    <AboutTags about={claim.about} />
                    <Notes claim={claim} />
                </div>
                <div className="flex flex-wrap items-center gap-1">
                    {claim.factId !== null && claim.documentId !== null && (
                        <button
                            type="button"
                            aria-expanded={open}
                            onClick={() => setOpen((current) => !current)}
                            className="min-h-11 cursor-pointer px-3 text-[13px] font-semibold underline underline-offset-4"
                        >
                            {open ? t('Hide') : t('Where does it say this?')}
                        </button>
                    )}
                    {canManage && !claim.forced && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() =>
                                onChoose(
                                    claim.leftOut
                                        ? suggestedOut
                                            ? 'add'
                                            : null
                                        : suggestedOut
                                          ? null
                                          : 'omit',
                                )
                            }
                            className={cn(
                                'min-h-11 cursor-pointer rounded-full border-[1.5px] px-4 text-[13px] font-semibold transition-colors disabled:cursor-default',
                                claim.leftOut && suggestedOut
                                    ? 'border-cc-accent-deep bg-cc-accent-tint text-cc-accent-deep'
                                    : 'border-cc-border-strong bg-cc-panel hover:border-cc-ink',
                            )}
                        >
                            {claim.leftOut
                                ? suggestedOut
                                    ? t('Take in anyway')
                                    : t('Put back')
                                : t('Leave out')}
                        </button>
                    )}
                </div>
            </div>
            {claim.leftOut && claim.reason && (
                <p className="pb-1 text-[13px] leading-[1.5] text-cc-accent-deep">
                    {t('Howy leaves this out: :reason', {
                        reason: claim.reason,
                    })}
                </p>
            )}
            {claim.exception && !claim.leftOut && (
                <div className="mr-2 mb-1 flex flex-col gap-1.5 rounded-lg border border-cc-border bg-cc-panel px-3.5 py-3">
                    <span className="text-[12px] font-semibold text-cc-accent-deep">
                        {t('Exception: the rule stays as it is')}
                    </span>
                    <span className="text-[14px] leading-[1.5]">
                        {claim.exception.rule.statement}
                    </span>
                    {claim.exception.explanation && (
                        <span className="text-[13px] leading-[1.5] text-cc-muted">
                            {claim.exception.explanation}
                        </span>
                    )}
                    <KnownSource existing={claim.exception.rule} />
                </div>
            )}
            {open && claim.factId !== null && claim.documentId !== null && (
                <div className="pr-2 pb-2">
                    <FactPassage
                        documentId={claim.documentId}
                        versionId={versionId}
                        factId={claim.factId}
                    />
                </div>
            )}
        </li>
    );
}

function Notes({ claim }: { claim: ContributionClaim }) {
    const t = useTranslations();
    const notes = [
        claim.also.length > 0
            ? t('Also said in: :where', { where: claim.also.join(', ') })
            : null,
        claim.corrects
            ? t('Takes the place of: “:statement”', {
                  statement: claim.corrects,
              })
            : null,
        claim.fromHistory ? t('From earlier in the thread') : null,
        claim.unchecked ? t('Not compared with what is known') : null,
    ].filter(Boolean);

    return notes.length === 0 ? null : (
        <span className="text-[12px] leading-[1.5] text-cc-muted">
            {notes.join(' · ')}
        </span>
    );
}
