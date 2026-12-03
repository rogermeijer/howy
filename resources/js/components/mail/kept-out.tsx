import { Form } from '@inertiajs/react';
import EmailAttachmentController from '@/actions/App/Http/Controllers/EmailAttachmentController';
import { Button } from '@/components/ui/button';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import type { KeptOut } from '@/types';

/**
 * A file that was kept out, said as it is: by whom and when, or why Howy did.
 */
export function useKeptOut() {
    const t = useTranslations();
    const formatDate = useFormatDate();

    return ({ by, at, reason }: KeptOut): string => {
        if (reason) {
            return t('Not taken in: :reason', { reason });
        }

        const date = at ? formatDate(at) : null;

        return by && date
            ? t('Rejected before by :name on :date', { name: by, date })
            : date
              ? t('Rejected before on :date', { date })
              : t('Rejected before');
    };
}

/**
 * Fetches the file from the mailbox again, to be looked at once more.
 */
export function ProcessAnyway({
    emailId,
    index,
}: {
    emailId: number;
    index: number;
}) {
    const t = useTranslations();

    return (
        <Form
            {...EmailAttachmentController.store.form([emailId, index])}
            options={{ preserveScroll: true }}
            className="flex"
        >
            {({ processing }) => (
                <Button
                    type="submit"
                    variant="outline"
                    className="h-10 bg-cc-panel"
                    disabled={processing}
                >
                    {t('Process it anyway')}
                </Button>
            )}
        </Form>
    );
}
