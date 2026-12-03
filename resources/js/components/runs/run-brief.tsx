import { claimsText } from '@/components/runs/run-claims';
import { ReadingReasons } from '@/components/runs/reading-reasons';
import { useTranslations } from '@/hooks/use-translations';
import type { DetailedRun } from '@/types';

/**
 * What a run came to, in a few lines, between the emails of its thread: how a
 * mail was read and what followed, what was answered, for whom something was
 * learned. Everything else is in the sheet.
 */
export function RunBrief({ run }: { run: DetailedRun }) {
    const t = useTranslations();
    const { reading, answer, reply, document } = run.details;
    const claims = claimsText(run.claims, t);
    const sent = reply?.status === 'sent';

    return (
        <div className="flex flex-col gap-3 text-[14px] leading-[1.55]">
            {reading && (
                <>
                    {reading.summary && <p>{reading.summary}</p>}
                    {(reading.decisions.length > 0 ||
                        reading.context.length > 0) && (
                        <ReadingReasons reading={reading} />
                    )}
                </>
            )}

            {answer && (
                <>
                    {/* A reply that went out stands in the thread itself. */}
                    {!sent && (
                        <p className="line-clamp-4 break-words whitespace-pre-line">
                            {answer.answer ??
                                t('The knowledge base gave no answer.')}
                        </p>
                    )}
                    <p className="cc-caption">
                        {[
                            claims,
                            answer.confidence !== null &&
                                t(':percent% sure', {
                                    percent: Math.round(
                                        answer.confidence * 100,
                                    ),
                                }),
                            answer.citations.length === 1
                                ? t('from 1 source')
                                : answer.citations.length > 1
                                  ? t('from :count sources', {
                                        count: answer.citations.length,
                                    })
                                  : null,
                            reply && !sent ? reply.statusLabel : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </>
            )}

            {!answer && claims && <p>{claims}</p>}

            {document?.summary && !claims && (
                <p className="line-clamp-3">{document.summary}</p>
            )}

            {!reading && !answer && !claims && !document?.summary && (
                <p className="cc-caption">
                    {run.outcomeLabel ?? run.statusLabel}
                </p>
            )}
        </div>
    );
}
