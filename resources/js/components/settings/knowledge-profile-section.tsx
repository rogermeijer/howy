import { router, useForm, usePoll } from '@inertiajs/react';
import { AlertTriangle, PenLine, RefreshCw } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { useEffect, useState } from 'react';
import KnowledgeProfileController from '@/actions/App/Http/Controllers/Settings/KnowledgeProfileController';
import { WithHowy } from '@/components/brand/howy-name';
import { Section } from '@/components/cc/section';
import InputError from '@/components/input-error';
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
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { KnowledgeProfile } from '@/types';

type Props = {
    profile: KnowledgeProfile;
    canManage: boolean;
};

type Mode = 'howy' | 'self';

/**
 * What the knowledge base is about, and who keeps that up to date: Howy, from
 * what is shared and approved, or the account itself. Taking it over is a
 * choice with a price, so it is confirmed: the text stops growing along, and
 * an outdated one makes Howy flag documents that do belong.
 */
export function KnowledgeProfileSection({ profile, canManage }: Props) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const stored: Mode = profile.isManual ? 'self' : 'howy';
    const [mode, setMode] = useState<Mode>(stored);
    const [confirming, setConfirming] = useState(false);
    const [understood, setUnderstood] = useState(false);
    const [processing, setProcessing] = useState(false);
    const form = useForm({ text: profile.text ?? '' });

    // Howy writes it in the background: show it once it is there.
    const { start, stop } = usePoll(
        4000,
        { only: ['knowledgeProfile'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (profile.isBeingWritten) {
            start();
        }

        return stop;
    }, [profile.isBeingWritten, start, stop]);

    const confirm = (open: boolean) => {
        setConfirming(open);
        setUnderstood(false);
    };

    const save = () =>
        form.submit(KnowledgeProfileController.update(), {
            preserveScroll: true,
            onFinish: () => confirm(false),
        });

    const handBack = () =>
        router.delete(KnowledgeProfileController.destroy.url(), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                confirm(false);
            },
        });

    const date = profile.writtenAt
        ? formatDate(profile.writtenAt, { dateStyle: 'medium' })
        : '';

    const status =
        stored === 'self'
            ? t('Written by :name on :date.', {
                  name: profile.writtenBy ?? t('unknown'),
                  date,
              })
            : profile.isBeingWritten
              ? t('Howy is writing it anew. Until then, your text still holds.')
              : profile.text
                ? t('Last changed by Howy on :date.', { date })
                : t('Howy writes this once something is approved.');

    return (
        <Section
            title={t('What this knowledge base is about')}
            description={
                <WithHowy
                    text={t(
                        'Howy holds every new document and email against this, and warns when something does not seem to belong.',
                    )}
                />
            }
            action={
                <span
                    className={cn(
                        'cc-tag',
                        stored === 'howy'
                            ? 'cc-tag-decision'
                            : 'cc-tag-pending',
                    )}
                >
                    {stored === 'howy' ? t('Automatic') : t('Self-maintained')}
                </span>
            }
        >
            {canManage && (
                <div
                    role="radiogroup"
                    aria-label={t('Who keeps this up to date')}
                    className="grid gap-3 sm:grid-cols-2"
                >
                    <ModeOption
                        icon={RefreshCw}
                        title={
                            <WithHowy text={t('Howy keeps it up to date')} />
                        }
                        description={t(
                            'Built from what you share and approve. It grows along with the knowledge base. Recommended.',
                        )}
                        checked={mode === 'howy'}
                        onSelect={() => setMode('howy')}
                    />
                    <ModeOption
                        icon={PenLine}
                        title={t('We write it ourselves')}
                        description={t(
                            'Your text replaces it and no longer grows along. Keeping it right is up to you.',
                        )}
                        checked={mode === 'self'}
                        onSelect={() => setMode('self')}
                    />
                </div>
            )}

            {mode === 'self' && canManage ? (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (stored === 'self') {
                            save();
                        } else {
                            confirm(true);
                        }
                    }}
                    className="flex flex-col gap-4"
                >
                    <p className="flex gap-2 rounded-[8px] bg-cc-pending-bg px-3 py-2 text-[13px] leading-[1.5] text-cc-pending-fg">
                        <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                        <span>
                            {t(
                                'Keep this up to date yourself. What comes in no longer changes it, and an outdated text makes Howy flag documents that do belong.',
                            )}
                        </span>
                    </p>
                    <div className="grid gap-2">
                        <Label htmlFor="knowledge-profile">
                            {t('What belongs here, and what does not')}
                        </Label>
                        <Textarea
                            id="knowledge-profile"
                            value={form.data.text}
                            onChange={(event) =>
                                form.setData('text', event.target.value)
                            }
                            maxLength={profile.maxLength}
                            className="min-h-40 border-cc-border-strong bg-cc-panel leading-[1.6]"
                            required
                        />
                        <InputError message={form.errors.text} />
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <Button
                            type="submit"
                            className="h-10"
                            disabled={
                                form.processing ||
                                (stored === 'self' && !form.isDirty)
                            }
                        >
                            {stored === 'self'
                                ? t('Save')
                                : t('Take over from Howy')}
                        </Button>
                        <span className="cc-caption">
                            {stored === 'self'
                                ? status
                                : t(
                                      'Not saved. Howy still keeps it up to date.',
                                  )}
                        </span>
                    </div>
                </form>
            ) : (
                <div className="flex flex-col gap-3">
                    {profile.text && (
                        <p className="rounded-xl bg-cc-raised px-4 py-3.5 text-[14px] leading-[1.6] whitespace-pre-line text-cc-ink">
                            {profile.text}
                        </p>
                    )}
                    {stored === 'self' && canManage ? (
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                className="h-10"
                                onClick={() => confirm(true)}
                            >
                                <RefreshCw />
                                {t('Let Howy keep it up to date')}
                            </Button>
                            <span className="cc-caption">
                                {t('Not saved. Your own text still holds.')}
                            </span>
                        </div>
                    ) : (
                        <p className="cc-caption">
                            <WithHowy text={status} />
                        </p>
                    )}
                </div>
            )}

            <Dialog open={confirming} onOpenChange={confirm}>
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[520px]">
                    {mode === 'self' ? (
                        <>
                            <div className="flex size-10 items-center justify-center rounded-full bg-cc-pending-bg text-cc-pending-fg">
                                <AlertTriangle className="size-5" />
                            </div>
                            <DialogTitle className="cc-subtitle">
                                {t('Keep this up to date yourselves?')}
                            </DialogTitle>
                            <DialogDescription className="cc-caption">
                                <WithHowy
                                    text={t(
                                        'Howy stops building this on the information that comes in.',
                                    )}
                                />
                            </DialogDescription>
                            <ul className="cc-caption flex list-disc flex-col gap-2 pl-5">
                                <li>
                                    {t(
                                        'New documents, emails and changes no longer change it, also when your organisation does something new.',
                                    )}
                                </li>
                                <li>
                                    {t(
                                        'If it is no longer right, Howy wrongly flags documents as not belonging, or misses ones that do not.',
                                    )}
                                </li>
                                <li>
                                    {t(
                                        'You can hand it back at any time. Howy then writes it anew and your text is replaced.',
                                    )}
                                </li>
                            </ul>
                            <label className="flex cursor-pointer items-start gap-2.5 rounded-xl border border-cc-border-strong px-3.5 py-3 text-[13px] font-semibold">
                                <Checkbox
                                    checked={understood}
                                    onCheckedChange={(value) =>
                                        setUnderstood(value === true)
                                    }
                                    className="mt-px size-[18px] border-cc-border-strong"
                                />
                                {t(
                                    'I understand that we keep this text up to date ourselves from now on.',
                                )}
                            </label>
                            <InputError message={form.errors.text} />
                        </>
                    ) : (
                        <>
                            <DialogTitle className="cc-subtitle">
                                {t('Let Howy keep it up to date?')}
                            </DialogTitle>
                            <DialogDescription className="cc-caption">
                                <WithHowy
                                    text={t(
                                        'Howy writes it anew from what is approved, and your text is replaced.',
                                    )}
                                />
                            </DialogDescription>
                        </>
                    )}
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-10">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        {mode === 'self' ? (
                            <Button
                                className="h-10"
                                disabled={!understood || form.processing}
                                onClick={save}
                            >
                                {t('Take over from Howy')}
                            </Button>
                        ) : (
                            <Button
                                className="h-10"
                                disabled={processing}
                                onClick={handBack}
                            >
                                {t('Let Howy keep it up to date')}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Section>
    );
}

/** One of the two ways to keep it up to date, as a card to choose. */
function ModeOption({
    icon: Icon,
    title,
    description,
    checked,
    onSelect,
}: {
    icon: ComponentType<{ className?: string }>;
    title: ReactNode;
    description: string;
    checked: boolean;
    onSelect: () => void;
}) {
    return (
        <label
            className={cn(
                'flex cursor-pointer gap-3 rounded-xl border-[1.5px] p-4 transition-colors has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50',
                checked
                    ? 'border-cc-ink bg-cc-panel'
                    : 'border-cc-border-strong bg-cc-panel hover:border-cc-muted',
            )}
        >
            <input
                type="radio"
                name="knowledge-profile-mode"
                checked={checked}
                onChange={onSelect}
                className="mt-1 size-4 shrink-0 accent-cc-ink"
            />
            <span className="flex min-w-0 flex-col gap-1">
                <span className="flex items-center gap-2 text-[14px] font-semibold">
                    <Icon className="size-4 shrink-0" />
                    <span>{title}</span>
                </span>
                <span className="cc-caption">{description}</span>
            </span>
        </label>
    );
}
