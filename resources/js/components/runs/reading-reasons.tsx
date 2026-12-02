import { Check, Minus } from 'lucide-react';
import { EmailSourceChip } from '@/components/knowledge/source-chip';
import { useTranslations } from '@/hooks/use-translations';
import type { ReadingDecision } from '@/types';

/** English source strings, translated where they are rendered. */
const actionLabels: Record<ReadingDecision['action'], string> = {
    answer: 'Answering',
    learn: 'Learning',
    history: 'Filing the thread',
};

/**
 * Why reading a mail led to what followed, or did not, and which earlier
 * mails of the thread were read along.
 */
export function ReadingReasons({
    reading,
}: {
    reading: {
        decisions: ReadingDecision[];
        context: { id: number; subject: string | null }[];
    };
}) {
    const t = useTranslations();

    if (reading.decisions.length === 0 && reading.context.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-3 text-[13px] leading-[1.5]">
            {reading.decisions.length > 0 && (
                <ul className="flex flex-col gap-1.5">
                    {reading.decisions.map((decision) => (
                        <li key={decision.action} className="flex gap-2">
                            {decision.taken ? (
                                <Check
                                    className="mt-0.5 size-3.5 shrink-0 text-cc-accent-deep"
                                    strokeWidth={2.5}
                                />
                            ) : (
                                <Minus className="mt-0.5 size-3.5 shrink-0 text-cc-faint" />
                            )}
                            <span className="text-cc-muted">
                                <span className="font-semibold text-cc-ink">
                                    {t(actionLabels[decision.action])}
                                </span>
                                {': '}
                                {decision.reasonLabel}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {reading.context.length > 0 && (
                <div className="flex flex-col gap-1.5">
                    <span className="text-[12px] text-cc-subtle">
                        {t('Read with earlier emails')}
                    </span>
                    <ul className="flex flex-wrap gap-1.5">
                        {reading.context.map((email) => (
                            <li key={email.id} className="max-w-full">
                                <EmailSourceChip
                                    subject={email.subject || t('(no subject)')}
                                    emailId={email.id}
                                />
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
