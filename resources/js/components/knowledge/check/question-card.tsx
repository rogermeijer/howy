import { useState } from 'react';
import { WithHowy } from '@/components/brand/howy-name';
import { Pick } from '@/components/knowledge/check/pick';
import { EntityPicker } from '@/components/knowledge/entities/entity-picker';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { ContributionQuestion, MentionAnswer } from '@/types';

export type QuestionAnswer = {
    answer: MentionAnswer | null;
    entity_id?: number;
    type_id?: number;
    name?: string;
    remember?: boolean;
};

type Draft = QuestionAnswer & { label: string };

/**
 * A name in what came in, and what it is: what Howy suggests in green, what
 * someone chose in ink. Without a suggestion someone has to choose.
 */
export function QuestionCard({
    question,
    types,
    canManage,
    busy,
    onAnswer,
}: {
    question: ContributionQuestion;
    types: { id: number; name: string }[];
    canManage: boolean;
    busy: boolean;
    onAnswer: (answer: QuestionAnswer) => void;
}) {
    const t = useTranslations();
    const [open, setOpen] = useState(false);
    const [picking, setPicking] = useState(false);
    const [naming, setNaming] = useState(false);
    const [pending, setPending] = useState<Draft | null>(null);

    const { mention, choice, suggestion, suggested, entity } = question;
    const disabled = !canManage || busy || question.judging;
    const compact = question.certain && choice === null && !open;
    const typeName = (id: number | null) =>
        types.find((type) => type.id === id)?.name;

    // A word that is no name is nothing to remember.
    const isWorthRemembering = /\p{Lu}/u.test(mention);

    const choose = (draft: Draft, names: string[]) => {
        const known = names.some(
            (name) => name.toLowerCase() === mention.toLowerCase(),
        );

        if (known || !isWorthRemembering) {
            onAnswer(draft);
        } else {
            setPending(draft);
        }
    };

    const chooseEntity = (
        id: number,
        name: string,
        aliases: string[] = [],
        isName = false,
    ) =>
        choose(
            { answer: 'existing', entity_id: id, label: name },
            isName ? [mention] : [name, ...aliases],
        );

    const others = question.candidates.filter(
        (candidate) => candidate.id !== suggested?.id,
    );
    const elsewhere =
        choice === 'existing' &&
        entity !== null &&
        entity.id !== suggested?.id &&
        !others.some((candidate) => candidate.id === entity.id)
            ? entity
            : null;
    const ownNew =
        choice === 'new' && question.chosenName !== null
            ? {
                  name: question.chosenName,
                  type: typeName(question.chosenTypeId),
              }
            : null;

    return (
        <article
            className={cn(
                'flex flex-col gap-3.5 rounded-2xl border-[1.5px] bg-cc-panel p-4 sm:p-5',
                question.open ? 'border-cc-ink' : 'border-cc-border',
            )}
        >
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <div className="flex min-w-0 flex-[1_1_300px] flex-wrap items-center gap-x-3 gap-y-2">
                    <h3 className="text-[17px] leading-[1.3] font-bold break-words">
                        {title(question, t, typeName)}
                    </h3>
                    <Tag question={question} />
                </div>
                <span className="cc-caption">{covers(question, t)}</span>
            </div>
            {(question.context || question.reason) && (
                <p className="text-[14px] leading-[1.6] text-cc-muted">
                    {question.context && (
                        <>
                            “<Marked text={question.context} mark={mention} />
                            ”{' '}
                        </>
                    )}
                    {question.reason && <WithHowy text={question.reason} />}
                </p>
            )}
            {question.samples.length > 1 && (
                <ul className="flex list-disc flex-col gap-1 pl-5 text-[14px] leading-[1.55]">
                    {question.samples.map((sample) => (
                        <li key={sample}>
                            <Marked text={sample} mark={mention} />
                        </li>
                    ))}
                </ul>
            )}
            {question.judging && (
                <p
                    role="status"
                    className="rounded-xl bg-cc-question-bg px-3 py-2.5 text-[13px] text-cc-question-fg"
                >
                    <WithHowy
                        text={t(
                            'Howy judges again what is about this. You can go on once that is done.',
                        )}
                    />
                </p>
            )}
            {compact ? (
                canManage && (
                    <Button
                        variant="outline"
                        className="h-11 self-start bg-cc-panel"
                        disabled={disabled}
                        onClick={() => setOpen(true)}
                    >
                        {t('Change')}
                    </Button>
                )
            ) : (
                <div
                    role="group"
                    aria-label={title(question, t, typeName)}
                    className="flex flex-wrap gap-2"
                >
                    {suggested && suggestion === 'existing' && (
                        <Pick
                            picked={
                                choice === 'existing' &&
                                entity?.id === suggested.id
                            }
                            suggested={choice === null}
                            disabled={disabled}
                            onPick={() =>
                                chooseEntity(
                                    suggested.id,
                                    suggested.name,
                                    [],
                                    question.isName,
                                )
                            }
                        >
                            {suggested.name}
                        </Pick>
                    )}
                    {suggestion === 'new' && question.newName && (
                        <Pick
                            picked={false}
                            suggested={choice === null}
                            disabled={disabled}
                            onPick={() => onAnswer({ answer: null })}
                        >
                            {t('New: :name', {
                                name: [
                                    question.newName,
                                    typeName(question.typeId),
                                ]
                                    .filter(Boolean)
                                    .join(' · '),
                            })}
                        </Pick>
                    )}
                    {ownNew && (
                        <Pick
                            picked
                            suggested={false}
                            disabled={disabled}
                            onPick={() => setNaming(true)}
                        >
                            {t('New: :name', {
                                name: [ownNew.name, ownNew.type]
                                    .filter(Boolean)
                                    .join(' · '),
                            })}
                        </Pick>
                    )}
                    {others.map((candidate) => (
                        <Pick
                            key={candidate.id}
                            picked={
                                choice === 'existing' &&
                                entity?.id === candidate.id
                            }
                            suggested={false}
                            disabled={disabled}
                            onPick={() =>
                                chooseEntity(candidate.id, candidate.name)
                            }
                        >
                            {candidate.name}
                        </Pick>
                    ))}
                    {elsewhere && (
                        <Pick
                            picked
                            suggested={false}
                            disabled={disabled}
                            onPick={() => setPicking(true)}
                        >
                            {elsewhere.name}
                        </Pick>
                    )}
                    <Pick
                        picked={false}
                        suggested={false}
                        disabled={disabled}
                        onPick={() => setPicking(true)}
                    >
                        {suggestion === 'new' || suggestion === 'outside'
                            ? t('One we know')
                            : t('Another one')}
                    </Pick>
                    {types.length > 0 && (
                        <Pick
                            picked={false}
                            suggested={false}
                            disabled={disabled}
                            onPick={() => setNaming(true)}
                        >
                            {suggestion === 'new'
                                ? t('Another name')
                                : t('A new one')}
                        </Pick>
                    )}
                    {question.organisation && (
                        <>
                            <Pick
                                picked={choice === 'own'}
                                suggested={false}
                                disabled={disabled}
                                onPick={() => onAnswer({ answer: 'own' })}
                            >
                                {t('That is us')}
                            </Pick>
                            <Pick
                                picked={choice === 'outside'}
                                suggested={
                                    suggestion === 'outside' && choice === null
                                }
                                disabled={disabled}
                                onPick={() => onAnswer({ answer: 'outside' })}
                            >
                                {t('Does not belong here')}
                            </Pick>
                        </>
                    )}
                    <Pick
                        picked={choice === 'none'}
                        suggested={false}
                        disabled={disabled}
                        onPick={() => onAnswer({ answer: 'none' })}
                    >
                        {t('Do not link')}
                    </Pick>
                </div>
            )}
            <Outcome question={question} />

            <EntityPicker
                open={picking}
                onOpenChange={setPicking}
                title={t('What is “:mention”?', { mention })}
                onPick={(option) => {
                    setPicking(false);
                    chooseEntity(option.id, option.name, option.aliases);
                }}
            />
            {naming && (
                <NameDialog
                    question={question}
                    types={types}
                    onClose={() => setNaming(false)}
                    onName={(name, typeId) => {
                        setNaming(false);
                        choose(
                            {
                                answer: 'new',
                                name,
                                type_id: typeId,
                                label: name,
                            },
                            [name],
                        );
                    }}
                />
            )}
            {/* Closed without an answer, nothing was chosen. */}
            <Dialog
                open={pending !== null}
                onOpenChange={(isOpen) => !isOpen && setPending(null)}
            >
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                    <DialogTitle className="cc-subtitle">
                        {t('Remember “:mention” as another name for :name?', {
                            mention,
                            name: pending?.label ?? '',
                        })}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        <WithHowy
                            text={t(
                                'Next time Howy knows what it means, as long as the rest fits.',
                            )}
                        />
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        {[false, true].map((remember) => (
                            <Button
                                key={String(remember)}
                                variant={remember ? 'default' : 'outline'}
                                className="h-11"
                                onClick={() => {
                                    if (pending) {
                                        onAnswer({ ...pending, remember });
                                    }

                                    setPending(null);
                                }}
                            >
                                {remember
                                    ? t('Yes, remember')
                                    : t('No, just this time')}
                            </Button>
                        ))}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </article>
    );
}

type Translate = ReturnType<typeof useTranslations>;

function title(
    question: ContributionQuestion,
    t: Translate,
    typeName: (id: number | null) => string | undefined,
): string {
    const { mention, answer, entity } = question;

    if (answer === null) {
        return question.organisation
            ? t('This is about :mention. What is it to us?', { mention })
            : t('What is “:mention”?', { mention });
    }

    if (answer === 'existing' && entity !== null) {
        return entity.name.toLowerCase() === mention.toLowerCase()
            ? t('This is about :name', { name: entity.name })
            : t('“:mention” is :name', { mention, name: entity.name });
    }

    if (answer === 'new') {
        return t(':name is new: :type', {
            name: question.chosenName ?? question.newName ?? mention,
            type: (
                typeName(question.chosenTypeId ?? question.typeId) ?? ''
            ).toLowerCase(),
        });
    }

    if (answer === 'own') {
        return t('“:mention” is us', { mention });
    }

    return answer === 'outside'
        ? t('This is about :mention, which does not belong here', { mention })
        : t('“:mention” is not linked to anything', { mention });
}

function covers(question: ContributionQuestion, t: Translate): string {
    const facts = question.statements + question.facts;

    return [
        facts === 1 ? t('1 fact') : t(':count facts', { count: facts }),
        question.statements > 0 ? t('in the email') : null,
        ...question.documents,
    ]
        .filter(Boolean)
        .join(', ');
}

function Tag({ question }: { question: ContributionQuestion }) {
    const t = useTranslations();
    const [label, style] = question.open
        ? [t('Choose first'), 'bg-cc-pending-bg text-cc-pending-fg']
        : question.choice !== null
          ? [t('Chosen'), 'bg-cc-accent-tint text-cc-accent-deep']
          : question.certain
            ? [t('Certain'), 'bg-cc-raised text-cc-muted']
            : question.suggestion === 'new'
              ? [t('New to us'), 'bg-cc-knowledge-bg text-cc-knowledge-fg']
              : [t('Guess of Howy'), 'bg-cc-action-bg text-cc-action-fg'];

    return (
        <span
            className={cn(
                'rounded-full px-2.5 py-1 text-[12px] font-semibold',
                style,
            )}
        >
            {label}
        </span>
    );
}

/** What approving makes of it. */
function Outcome({ question }: { question: ContributionQuestion }) {
    const t = useTranslations();
    const lines = [
        question.answer === 'new' ? t('Approving adds it.') : null,
        question.answer === 'own' || question.answer === 'none'
            ? t('It holds for the whole organisation.')
            : null,
        question.answer === 'outside'
            ? t('What is about it is left out. You can put it back below.')
            : null,
        question.choice !== null && question.remember
            ? t('“:mention” is remembered as another name.', {
                  mention: question.mention,
              })
            : null,
    ].filter(Boolean);

    return lines.length === 0 ? null : (
        <p className="text-[13px] leading-[1.5] text-cc-muted">
            {lines.join(' ')}
        </p>
    );
}

function NameDialog({
    question,
    types,
    onClose,
    onName,
}: {
    question: ContributionQuestion;
    types: { id: number; name: string }[];
    onClose: () => void;
    onName: (name: string, typeId: number) => void;
}) {
    const t = useTranslations();
    const [name, setName] = useState(
        question.chosenName ?? question.newName ?? question.mention,
    );
    const [type, setType] = useState(
        String(question.chosenTypeId ?? question.typeId ?? types[0]?.id ?? ''),
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                <DialogTitle className="cc-subtitle">
                    {t('A new one')}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t('It is added when you approve.')}
                </DialogDescription>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        onName(name.trim(), Number(type));
                    }}
                    className="flex flex-col gap-5"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="question-name">{t('Name')}</Label>
                        <Input
                            id="question-name"
                            value={name}
                            maxLength={160}
                            onChange={(event) => setName(event.target.value)}
                            className="h-11"
                            required
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="question-type">{t('Kind')}</Label>
                        <Select value={type} onValueChange={setType}>
                            <SelectTrigger
                                id="question-type"
                                className="h-11 w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {types.map((item) => (
                                    <SelectItem
                                        key={item.id}
                                        value={String(item.id)}
                                    >
                                        {item.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            className="h-11"
                            disabled={name.trim() === '' || type === ''}
                        >
                            {t('Use this')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Marked({ text, mark }: { text: string; mark: string }) {
    const at = text.toLowerCase().indexOf(mark.toLowerCase());

    if (mark === '' || at === -1) {
        return <>{text}</>;
    }

    return (
        <>
            {text.slice(0, at)}
            <mark className="rounded bg-cc-highlight px-1 font-semibold text-cc-ink">
                {text.slice(at, at + mark.length)}
            </mark>
            {text.slice(at + mark.length)}
        </>
    );
}
