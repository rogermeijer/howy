import { AlertTriangle } from 'lucide-react';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { Misfit } from '@/types';

/**
 * That a document may not belong in the knowledge base, and why: what it is
 * about as against the knowledge base, how much of it does not belong, and
 * what it contradicts.
 */
export function MisfitNotice({
    misfit,
    conflicts,
    className,
}: {
    misfit: Misfit;
    conflicts: number;
    className?: string;
}) {
    const t = useTranslations();
    const details = [
        misfit.unfitting > 0
            ? t(':count of :total sections do not belong here', {
                  count: misfit.unfitting,
                  total: misfit.sections,
              })
            : null,
        conflicts > 0 ? `${t('Contradictions')}: ${conflicts}` : null,
    ].filter(Boolean);

    return (
        <div
            role="note"
            className={cn(
                'flex gap-3 rounded-2xl bg-cc-pending-bg px-5 py-4 text-cc-pending-fg',
                className,
            )}
        >
            <AlertTriangle className="mt-0.5 size-5 shrink-0" />
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-[15px] font-semibold">
                    {misfit.verdict === 'misfit'
                        ? t(
                              'This document probably does not belong in the knowledge base',
                          )
                        : t(
                              'This document may not belong in the knowledge base',
                          )}
                </p>
                {misfit.reason && (
                    <p className="text-[14px] leading-[1.55] text-cc-ink">
                        {misfit.reason}
                    </p>
                )}
                {details.length > 0 && (
                    <p className="text-[13px]">{details.join(' · ')}</p>
                )}
                {misfit.headings.length > 0 &&
                    misfit.unfitting < misfit.sections && (
                        <p className="text-[13px] text-cc-ink">
                            {misfit.headings.join(', ')}
                        </p>
                    )}
            </div>
        </div>
    );
}
