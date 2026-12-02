import { router } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useState } from 'react';
import EmailStatementController from '@/actions/App/Http/Controllers/EmailStatementController';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import type { InterpretedStatement } from '@/types';

/**
 * Deciding on a statement of a mail: let it in or keep it out, or, once it is
 * in, mark what its sender asked as done.
 */
export function StatementDecision({
    emailId,
    statement,
}: {
    emailId: number;
    statement: InterpretedStatement;
}) {
    const t = useTranslations();
    const [busy, setBusy] = useState(false);

    const decide = (action: 'approve' | 'reject' | 'handled') =>
        router.post(
            EmailStatementController[action].url({
                email: emailId,
                statement: statement.id,
            }),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    // In the knowledge base already: the sender's request is for an admin to
    // deal with by hand, and then to mark done.
    if (statement.review !== 'pending') {
        return (
            <div className="flex flex-wrap gap-2 pt-1">
                <Button
                    variant="outline"
                    className="h-10"
                    disabled={busy}
                    onClick={() => decide('handled')}
                >
                    <Check />
                    {t('Mark as done')}
                </Button>
            </div>
        );
    }

    return (
        <div className="flex flex-wrap gap-2 pt-1">
            <Button
                className="h-10"
                disabled={busy}
                onClick={() => decide('approve')}
            >
                <Check />
                {statement.verdict === 'conflict'
                    ? t('Approve change')
                    : t('Add to knowledge base')}
            </Button>
            <Button
                variant="outline"
                className="h-10"
                disabled={busy}
                onClick={() => decide('reject')}
            >
                <X />
                {t('Reject')}
            </Button>
        </div>
    );
}
