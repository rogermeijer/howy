import { router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useState } from 'react';
import { EntityPicker } from '@/components/knowledge/entities/entity-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslations } from '@/hooks/use-translations';
import entityLinkRoutes from '@/routes/knowledge/entity-links';
import type { EntityChip } from '@/types';

/** What a link is on: knowledge can also be ignored, a mail cannot. */
export type CorrectTarget = 'fact' | 'document' | 'thread';

type Answer = 'other' | 'company' | 'outside';

/**
 * Taking a client or project off something asks what it is about then:
 * another one, the whole organisation, or it does not belong here. Nothing
 * becomes company knowledge by itself: Howy holds it against what is known
 * there first.
 */
export function CorrectLink({
    chip,
    target,
    facts = 0,
}: {
    chip: EntityChip;
    target: CorrectTarget;
    /** A document's facts about it, which go along. */
    facts?: number;
}) {
    const t = useTranslations();
    const [picking, setPicking] = useState(false);
    const [asking, setAsking] = useState<{
        answer: Answer;
        entityId?: number;
        name?: string;
    } | null>(null);
    const [withFacts, setWithFacts] = useState(true);
    const [busy, setBusy] = useState(false);

    const send = (answer: Answer, entityId?: number, along = true) =>
        router.post(
            entityLinkRoutes.correct.url(chip.linkId),
            { answer, entity_id: entityId ?? null, with_facts: along },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    setPicking(false);
                    setAsking(null);
                },
            },
        );

    // A document says more than itself: what it means for it is asked first.
    const choose = (answer: Answer, entityId?: number, name?: string) => {
        if (target === 'document') {
            setWithFacts(true);
            setAsking({ answer, entityId, name });
        } else {
            send(answer, entityId);
        }
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <button
                        type="button"
                        disabled={busy}
                        aria-label={t('Not about :name', { name: chip.name })}
                        className="inline-flex size-9 cursor-pointer items-center justify-center rounded-full text-cc-subtle hover:text-cc-ink"
                    >
                        <X className="size-3.5" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="w-72">
                    <DropdownMenuLabel>
                        {t('Not about :name. What then?', { name: chip.name })}
                    </DropdownMenuLabel>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={() => setPicking(true)}>
                        {t('About another one…')}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => choose('company')}>
                        {target === 'thread'
                            ? t('Not about one')
                            : t('About the whole organisation')}
                    </DropdownMenuItem>
                    {target !== 'thread' && (
                        <DropdownMenuItem onSelect={() => choose('outside')}>
                            {t('Does not belong here')}
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            <EntityPicker
                open={picking}
                onOpenChange={setPicking}
                title={t('What is it about then?')}
                exceptId={chip.id}
                onPick={(entity) => {
                    if (target === 'document') {
                        setPicking(false);
                    }

                    choose('other', entity.id, entity.name);
                }}
            />

            <Dialog
                open={asking !== null}
                onOpenChange={(open) => !open && setAsking(null)}
            >
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[520px]">
                    <DialogTitle className="cc-subtitle">
                        {asking?.answer === 'outside'
                            ? t('Ignore this document?')
                            : asking?.answer === 'other'
                              ? t('About :name instead of :old?', {
                                    name: asking.name ?? '',
                                    old: chip.name,
                                })
                              : t(
                                    'About the whole organisation instead of :old?',
                                    { old: chip.name },
                                )}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        {asking?.answer === 'outside'
                            ? t(
                                  'Its passages and the facts only it states count nowhere any more: not for a client, not for the whole organisation. It stays visible, and you can put it back.',
                              )
                            : t(
                                  'Howy first holds it against what is known there. Where nothing contradicts it, it changes; where something does, you decide on the check page. Until then it stays as it is.',
                              )}
                    </DialogDescription>

                    {asking?.answer !== 'outside' && facts > 0 && (
                        <label className="flex cursor-pointer items-start gap-3 rounded-lg bg-cc-bg px-3.5 py-3 text-[14px] leading-[1.5]">
                            <Checkbox
                                checked={withFacts}
                                onCheckedChange={(checked) =>
                                    setWithFacts(checked === true)
                                }
                                className="mt-0.5"
                            />
                            <span>
                                {facts === 1
                                    ? t('Also for the 1 fact about :name', {
                                          name: chip.name,
                                      })
                                    : t(
                                          'Also for the :count facts about :name',
                                          { count: facts, name: chip.name },
                                      )}
                            </span>
                        </label>
                    )}

                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-10">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            className="h-10"
                            disabled={busy}
                            onClick={() =>
                                asking &&
                                send(asking.answer, asking.entityId, withFacts)
                            }
                        >
                            {asking?.answer === 'outside'
                                ? t('Ignore')
                                : t('Change')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
