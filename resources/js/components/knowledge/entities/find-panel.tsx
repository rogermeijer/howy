import { Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { WithHowy } from '@/components/brand/howy-name';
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
import { useTranslations } from '@/hooks/use-translations';
import inboxRuns from '@/routes/inbox/runs';
import contributionRoutes from '@/routes/knowledge/contributions';
import linkRunRoutes from '@/routes/knowledge/link-runs';
import type { EntityFind } from '@/types';

/**
 * Having Howy find what is known already: start it, see how far it is, what it
 * linked, what it is not sure of, and take it back.
 */
export function FindPanel({
    find,
    startUrl,
    name,
    only,
}: {
    find: EntityFind | null;
    startUrl: string;
    name: string;
    /** What to reload as it goes on. */
    only: string[];
}) {
    const t = useTranslations();
    const [asking, setAsking] = useState<'start' | 'undo' | null>(null);

    useAccountUpdates('runs', only);

    const link =
        'inline-flex min-h-11 items-center font-semibold text-cc-ink underline underline-offset-4';

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-[14px] text-cc-muted">
            <Button
                variant="outline"
                className="h-11 bg-cc-panel"
                disabled={find?.active}
                onClick={() => setAsking('start')}
            >
                <Search />
                {t('Find existing knowledge')}
            </Button>
            {find && (
                <span className="flex flex-wrap items-center gap-x-3">
                    <Link
                        href={inboxRuns.show(find.runId)}
                        className="hover:underline"
                    >
                        {find.active
                            ? t('Howy is looking: :count looked at', {
                                  count: find.looked,
                              })
                            : find.failed
                              ? t('It did not work')
                              : find.linked === 1
                                ? t('1 thing linked')
                                : t(':count things linked', {
                                      count: find.linked,
                                  })}
                    </Link>
                    {find.waits && (
                        <Link
                            href={contributionRoutes.show(find.runId)}
                            className={link}
                        >
                            {t('Howy is not sure of some of it')}
                        </Link>
                    )}
                    {!find.active && find.linked > 0 && (
                        <button
                            type="button"
                            onClick={() => setAsking('undo')}
                            className={`${link} cursor-pointer`}
                        >
                            {t('Take it back')}
                        </button>
                    )}
                </span>
            )}

            <Dialog
                open={asking !== null}
                onOpenChange={(open) => !open && setAsking(null)}
            >
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[480px]">
                    <DialogTitle className="cc-subtitle">
                        {asking === 'undo'
                            ? t('Take back what was linked?')
                            : t('Find what is known about :name?', { name })}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        <WithHowy
                            text={
                                asking === 'undo'
                                    ? t(
                                          'What was linked this time is not linked any more. What people linked stays.',
                                      )
                                    : t(
                                          'Howy goes through all facts, documents and emails it has read. Where a name stands in them, the AI model judges whether it is meant. What it is sure of is linked, the rest is asked.',
                                      )
                            }
                        />
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-11">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            className="h-11"
                            onClick={() => {
                                const options = {
                                    preserveScroll: true,
                                    onFinish: () => setAsking(null),
                                };

                                if (asking === 'undo' && find) {
                                    router.delete(
                                        linkRunRoutes.destroy.url(find.runId),
                                        options,
                                    );
                                } else {
                                    router.post(startUrl, {}, options);
                                }
                            }}
                        >
                            {asking === 'undo'
                                ? t('Yes, take it back')
                                : t('Find')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
