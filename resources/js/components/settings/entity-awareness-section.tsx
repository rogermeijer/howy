import { Link, router, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import EntityAwarenessController from '@/actions/App/Http/Controllers/Settings/EntityAwarenessController';
import EntityRelationTypeController from '@/actions/App/Http/Controllers/Settings/EntityRelationTypeController';
import EntityTypeController from '@/actions/App/Http/Controllers/Settings/EntityTypeController';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import entityRoutes from '@/routes/knowledge/entities';
import type {
    EntityAwareness,
    EntityTypeSetting,
    RelationTypeSetting,
} from '@/types';

const ANY = '__any__';

/**
 * Keeping track of which client, project or other kind of thing knowledge is
 * about: on or off, which kinds there are and how they relate.
 */
export function EntityAwarenessSection({
    awareness,
    canManage,
}: {
    awareness: EntityAwareness;
    canManage: boolean;
}) {
    const t = useTranslations();
    const [type, setType] = useState<EntityTypeSetting | 'new' | null>(null);
    const [connecting, setConnecting] = useState<{
        relation: RelationTypeSetting | null;
        fromId: number | null;
    } | null>(null);
    const [leaving, setLeaving] = useState(false);
    const [starting, setStarting] = useState(false);
    const { enabled, types, relationTypes } = awareness;
    const total = types.reduce((sum, item) => sum + item.count, 0);

    const toggle = (on: boolean) =>
        router.patch(
            EntityAwarenessController.update.url(),
            { enabled: on },
            { preserveScroll: true, onFinish: () => setLeaving(false) },
        );

    return (
        <Section
            title={t('Clients, projects and other kinds')}
            description={
                <WithHowy
                    text={t(
                        'Howy keeps track of which client or project knowledge is about, and uses it only where it fits.',
                    )}
                />
            }
            action={
                canManage && (
                    <span className="inline-flex items-center gap-2.5 text-[14px] font-semibold">
                        <Switch
                            on={enabled}
                            label={t('Keep track of clients and projects')}
                            onToggle={() =>
                                enabled
                                    ? setLeaving(true)
                                    : types.length === 0
                                      ? setStarting(true)
                                      : toggle(true)
                            }
                        />
                        {enabled ? t('On') : t('Off')}
                    </span>
                )
            }
        >
            {!enabled && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <Explain
                        title={t('What changes')}
                        items={[
                            t(
                                '“This client pays in 60 days” becomes an exception to your rule, not a contradiction.',
                            ),
                            t(
                                'A question about one project uses no knowledge about another.',
                            ),
                            t(
                                'Status and progress of a client or project becomes knowledge too.',
                            ),
                        ]}
                    />
                    <Explain
                        title={t('What goes to the AI model')}
                        items={[
                            t(
                                'Names and other names of the clients and projects it may be, with their description and a few facts.',
                            ),
                            t(
                                'Not the mail domains and addresses you fill in: Howy compares those itself.',
                            ),
                        ]}
                    />
                </div>
            )}

            {!canManage && (
                <p className="cc-caption">
                    {t(
                        'Only an administrator of this account can change these settings.',
                    )}
                </p>
            )}

            {enabled && (
                <>
                    <div className="flex flex-col gap-2.5">
                        <Heading
                            title={t('Kinds')}
                            canManage={canManage}
                            onAdd={() => setType('new')}
                        />
                        {types.map((item) => (
                            <KindRow
                                key={item.id}
                                type={item}
                                types={types}
                                relationTypes={relationTypes}
                                onChange={
                                    canManage ? () => setType(item) : undefined
                                }
                                onConnect={
                                    canManage
                                        ? (relation) =>
                                              setConnecting({
                                                  relation,
                                                  fromId: relation
                                                      ? relation.fromTypeId
                                                      : item.id,
                                              })
                                        : undefined
                                }
                            />
                        ))}
                    </div>
                    {types.length > 0 && (
                        <Link
                            href={entityRoutes.index()}
                            className="inline-flex min-h-11 items-center self-start text-[14px] font-semibold underline underline-offset-4"
                        >
                            {t('See all of them')}
                        </Link>
                    )}
                </>
            )}

            {starting && <StartDialog onClose={() => setStarting(false)} />}
            {type !== null && (
                <TypeDialog
                    type={type === 'new' ? null : type}
                    relationTypes={relationTypes}
                    onClose={() => setType(null)}
                />
            )}
            {connecting !== null && (
                <ConnectionDialog
                    relation={connecting.relation}
                    fromId={connecting.fromId}
                    types={types}
                    onClose={() => setConnecting(null)}
                />
            )}
            <Dialog open={leaving} onOpenChange={setLeaving}>
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                    <DialogTitle className="cc-subtitle">
                        {t('Switch off?')}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        <WithHowy
                            text={t(
                                'Howy recognises nothing new then. The :count that are there stay, with everything linked to them: answers keep taking them into account.',
                                { count: total },
                            )}
                        />
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-11">
                                {t('Keep it on')}
                            </Button>
                        </DialogClose>
                        <Button className="h-11" onClick={() => toggle(false)}>
                            {t('Yes, switch off')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Section>
    );
}

function nameOf(types: EntityTypeSetting[], id: number | null) {
    return types.find((type) => type.id === id)?.name;
}

function Switch({
    on,
    label,
    onToggle,
}: {
    on: boolean;
    label: string;
    onToggle: () => void;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={on}
            aria-label={label}
            onClick={onToggle}
            className={cn(
                'flex h-7 w-[46px] shrink-0 cursor-pointer items-center rounded-full border-[1.5px] px-[3px] transition-colors',
                on
                    ? 'justify-end border-cc-ink bg-cc-accent'
                    : 'justify-start border-cc-border-strong bg-cc-raised',
            )}
        >
            <span
                className={cn(
                    'size-[18px] rounded-full',
                    on ? 'bg-cc-ink' : 'bg-cc-faint',
                )}
            />
        </button>
    );
}

function Explain({ title, items }: { title: string; items: string[] }) {
    return (
        <div className="flex flex-col gap-2 rounded-2xl bg-cc-bg p-4">
            <h3 className="text-[14px] font-bold">{title}</h3>
            <ul className="flex list-disc flex-col gap-1.5 pl-5 text-[14px] leading-[1.55]">
                {items.map((item) => (
                    <li key={item}>
                        <WithHowy text={item} />
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Heading({
    title,
    canManage,
    onAdd,
}: {
    title: string;
    canManage: boolean;
    onAdd: () => void;
}) {
    const t = useTranslations();

    return (
        <div className="flex min-h-11 items-center justify-between gap-3">
            <h3 className="text-[15px] font-bold">{title}</h3>
            {canManage && (
                <Button
                    variant="outline"
                    className="h-10 bg-cc-panel"
                    onClick={onAdd}
                >
                    <Plus />
                    {t('Add')}
                </Button>
            )}
        </div>
    );
}

/**
 * A kind, with what it is connected to, read from its side.
 */
function KindRow({
    type,
    types,
    relationTypes,
    onChange,
    onConnect,
}: {
    type: EntityTypeSetting;
    types: EntityTypeSetting[];
    relationTypes: RelationTypeSetting[];
    onChange?: () => void;
    onConnect?: (relation: RelationTypeSetting | null) => void;
}) {
    const t = useTranslations();
    const highlighted = type.isEnabled && type.aiMayPropose;

    const connections = relationTypes.flatMap((relation) => {
        // "has project" says which kind already, "project of" does not.
        const phrase = (label: string, id: number | null) => {
            const other = nameOf(types, id) ?? t('any kind');

            return label.toLowerCase().endsWith(other.toLowerCase())
                ? label
                : `${label} ${other}`;
        };

        if ([null, type.id].includes(relation.fromTypeId)) {
            return [
                { relation, label: phrase(relation.name, relation.toTypeId) },
            ];
        }

        // Without a name of its own it reads the same both ways.
        return [null, type.id].includes(relation.toTypeId)
            ? [
                  {
                      relation,
                      label: phrase(
                          relation.inverseName ?? relation.name,
                          relation.fromTypeId,
                      ),
                  },
              ]
            : [];
    });

    return (
        <div className="flex flex-col gap-3 rounded-2xl border border-cc-border px-4 py-3.5">
            <div className="flex flex-wrap items-center justify-between gap-x-5 gap-y-2">
                <div className="flex min-w-0 flex-[1_1_300px] flex-col gap-0.5">
                    <span className="text-[15px] font-bold">
                        {type.name}{' '}
                        <span className="text-[13px] font-medium text-cc-muted">
                            {type.count}
                        </span>
                    </span>
                    {type.description && (
                        <span className="cc-caption">{type.description}</span>
                    )}
                    <span
                        className={cn(
                            'text-[13px] font-semibold',
                            highlighted
                                ? 'text-cc-accent-deep'
                                : 'text-cc-muted',
                        )}
                    >
                        <WithHowy
                            text={
                                !type.isEnabled
                                    ? t('Not recognised')
                                    : type.aiMayPropose
                                      ? t('Howy may propose new ones')
                                      : t('Only what you add yourself')
                            }
                        />
                    </span>
                </div>
                {onChange && (
                    <Button
                        variant="outline"
                        className="h-10 bg-cc-panel"
                        onClick={onChange}
                    >
                        {t('Change')}
                    </Button>
                )}
            </div>
            {(connections.length > 0 || onConnect) && (
                <div className="flex flex-wrap items-center gap-2">
                    {connections.map(({ relation, label }) => (
                        <Connection
                            key={relation.id}
                            label={label}
                            sharesKnowledge={relation.sharesKnowledge}
                            onChange={onConnect && (() => onConnect(relation))}
                        />
                    ))}
                    {onConnect && (
                        <button
                            type="button"
                            onClick={() => onConnect(null)}
                            className="inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-full border-[1.5px] border-cc-border-strong bg-cc-panel px-3 text-[13px] font-semibold hover:border-cc-ink"
                        >
                            <Plus className="size-3.5" />
                            {t('Connect to another kind')}
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

function Connection({
    label,
    sharesKnowledge,
    onChange,
}: {
    label: string;
    sharesKnowledge: boolean;
    onChange?: () => void;
}) {
    const t = useTranslations();
    const content = (
        <>
            {label}
            {sharesKnowledge && (
                <span className="font-medium text-cc-muted">
                    {t('shares knowledge')}
                </span>
            )}
        </>
    );
    const shape =
        'inline-flex min-h-9 flex-wrap items-center gap-x-1.5 rounded-full px-3 py-1 text-left text-[13px] font-semibold';

    return onChange ? (
        <button
            type="button"
            onClick={onChange}
            aria-label={t('Change: :name', { name: label })}
            className={cn(
                shape,
                'cursor-pointer border-[1.5px] border-cc-border-strong bg-cc-panel hover:border-cc-ink',
            )}
        >
            {content}
            <Pencil className="size-3.5 text-cc-subtle" />
        </button>
    ) : (
        <span className={cn(shape, 'bg-cc-bg')}>{content}</span>
    );
}

/**
 * Asked on switching on, as long as there are no kinds: what to keep track of.
 */
function StartDialog({ onClose }: { onClose: () => void }) {
    const t = useTranslations();
    const form = useForm({ client: true, project: true, related: true });
    const { client, project, related } = form.data;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto rounded-2xl bg-cc-panel p-7 sm:max-w-[520px]">
                <DialogTitle className="cc-subtitle">
                    {t('What do you want to keep track of?')}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t(
                        'Two examples to start with. You can rename them and add kinds of your own afterwards.',
                    )}
                </DialogDescription>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((data) => ({
                            enabled: true,
                            examples: [
                                data.client ? 'client' : null,
                                data.project ? 'project' : null,
                            ].filter((example) => example !== null),
                            related:
                                data.client && data.project && data.related,
                        }));
                        form.submit(EntityAwarenessController.update(), {
                            preserveScroll: true,
                            onSuccess: onClose,
                        });
                    }}
                    className="flex flex-col gap-5"
                >
                    <div className="flex flex-col gap-2.5">
                        <Check
                            on={client}
                            title={t('Clients')}
                            caption={t('An organisation we work for.')}
                            onChange={(on) => form.setData('client', on)}
                        />
                        <Check
                            on={project}
                            title={t('Projects')}
                            caption={t(
                                'Work with a beginning and an end, mostly for a client.',
                            )}
                            onChange={(on) => form.setData('project', on)}
                        />
                        {client && project && (
                            <div className="pl-7">
                                <Check
                                    on={related}
                                    title={t('Projects belong to clients')}
                                    caption={t(
                                        'A question about a project also uses what is known about its client, and the other way round.',
                                    )}
                                    onChange={(on) =>
                                        form.setData('related', on)
                                    }
                                />
                            </div>
                        )}
                        {!client && !project && (
                            <p className="cc-caption">
                                <WithHowy
                                    text={t(
                                        'Without a kind, Howy recognises nothing until you add one.',
                                    )}
                                />
                            </p>
                        )}
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11"
                            >
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            className="h-11"
                            disabled={form.processing}
                        >
                            {t('Switch on')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Check({
    on,
    title,
    caption,
    onChange,
}: {
    on: boolean;
    title: string;
    caption: string;
    onChange: (on: boolean) => void;
}) {
    return (
        <label className="flex cursor-pointer items-start gap-3 rounded-xl border-[1.5px] border-cc-border-strong px-4 py-3 hover:border-cc-ink">
            <Checkbox
                checked={on}
                onCheckedChange={(value) => onChange(value === true)}
                className="mt-0.5 size-[18px] border-cc-border-strong"
            />
            <span className="flex flex-col gap-0.5">
                <span className="text-[14px] font-semibold">{title}</span>
                <span className="cc-caption">{caption}</span>
            </span>
        </label>
    );
}

function TypeDialog({
    type,
    relationTypes,
    onClose,
}: {
    type: EntityTypeSetting | null;
    relationTypes: RelationTypeSetting[];
    onClose: () => void;
}) {
    const t = useTranslations();
    // What goes with it when it is removed.
    const relations = relationTypes
        .filter(
            (relation) =>
                type !== null &&
                [relation.fromTypeId, relation.toTypeId].includes(type.id),
        )
        .map((relation) => relation.name);
    const form = useForm({
        name: type?.name ?? '',
        description: type?.description ?? '',
        identification: type?.identification ?? '',
        is_enabled: type?.isEnabled ?? true,
        ai_may_propose: type?.aiMayPropose ?? true,
    });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto rounded-2xl bg-cc-panel p-7 sm:max-w-[520px]">
                <DialogTitle className="cc-subtitle">
                    {type ? type.name : t('A new kind')}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t('What it is and how to spot it go to the AI model.')}
                </DialogDescription>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.submit(
                            type
                                ? EntityTypeController.update(type.id)
                                : EntityTypeController.store(),
                            { preserveScroll: true, onSuccess: onClose },
                        );
                    }}
                    className="flex flex-col gap-5"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="type-name">{t('Name')}</Label>
                        <Input
                            id="type-name"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className="h-11"
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="type-description">
                            {t('What is it?')}
                        </Label>
                        <Textarea
                            id="type-description"
                            value={form.data.description}
                            onChange={(event) =>
                                form.setData('description', event.target.value)
                            }
                            rows={2}
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="type-identification">
                            <WithHowy text={t('How does Howy spot it?')} />
                        </Label>
                        <Textarea
                            id="type-identification"
                            value={form.data.identification}
                            onChange={(event) =>
                                form.setData(
                                    'identification',
                                    event.target.value,
                                )
                            }
                            rows={3}
                        />
                        <InputError message={form.errors.identification} />
                    </div>
                    <Option
                        on={form.data.is_enabled}
                        title={t('Howy recognises this kind')}
                        caption={t(
                            'Off: what is there stays, but nothing is added.',
                        )}
                        onToggle={() =>
                            form.setData('is_enabled', !form.data.is_enabled)
                        }
                    />
                    <Option
                        on={form.data.ai_may_propose}
                        title={t('Howy may propose new ones')}
                        caption={t(
                            'Switch it off when they come from another system, such as your CRM.',
                        )}
                        onToggle={() =>
                            form.setData(
                                'ai_may_propose',
                                !form.data.ai_may_propose,
                            )
                        }
                    />
                    {type && !type.inUse && relations.length > 0 && (
                        <p className="cc-caption">
                            {t('Removing this also removes: :relations.', {
                                relations: relations.join(', '),
                            })}
                        </p>
                    )}
                    <DialogFooter className="gap-2 sm:justify-between">
                        {type ? (
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11"
                                disabled={type.inUse}
                                title={
                                    type.inUse
                                        ? t('This is still in use.')
                                        : undefined
                                }
                                onClick={() =>
                                    router.delete(
                                        EntityTypeController.destroy.url(
                                            type.id,
                                        ),
                                        {
                                            preserveScroll: true,
                                            onSuccess: onClose,
                                        },
                                    )
                                }
                            >
                                {t('Remove')}
                            </Button>
                        ) : (
                            <span />
                        )}
                        <Button
                            type="submit"
                            className="h-11"
                            disabled={form.processing}
                        >
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * How one kind is connected to another.
 */
function ConnectionDialog({
    relation,
    fromId,
    types,
    onClose,
}: {
    relation: RelationTypeSetting | null;
    /** The kind it is seen from; null for any. */
    fromId: number | null;
    types: EntityTypeSetting[];
    onClose: () => void;
}) {
    const t = useTranslations();
    const from = nameOf(types, fromId) ?? t('any kind');
    const form = useForm({
        name: relation?.name ?? '',
        inverse_name: relation?.inverseName ?? '',
        shares_knowledge: relation?.sharesKnowledge ?? false,
        to: relation?.toTypeId
            ? String(relation.toTypeId)
            : (relation === null &&
                  types.find((type) => type.id !== fromId)?.id.toString()) ||
              ANY,
    });
    const to =
        form.data.to === ANY
            ? t('any kind')
            : (nameOf(types, Number(form.data.to)) ?? t('any kind'));

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto rounded-2xl bg-cc-panel p-7 sm:max-w-[520px]">
                <DialogTitle className="cc-subtitle">
                    {t('How is :name connected to another kind?', {
                        name: from,
                    })}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t('For example: a project belongs to a client.')}
                </DialogDescription>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((data) => ({
                            name: data.name,
                            inverse_name: data.inverse_name || null,
                            shares_knowledge: data.shares_knowledge,
                            from_entity_type_id: fromId,
                            to_entity_type_id:
                                data.to === ANY ? null : Number(data.to),
                        }));
                        form.submit(
                            relation
                                ? EntityRelationTypeController.update(
                                      relation.id,
                                  )
                                : EntityRelationTypeController.store(),
                            { preserveScroll: true, onSuccess: onClose },
                        );
                    }}
                    className="flex flex-col gap-5"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="relation-to">
                            {t('With which kind?')}
                        </Label>
                        <Select
                            value={form.data.to}
                            onValueChange={(value) => form.setData('to', value)}
                        >
                            <SelectTrigger
                                id="relation-to"
                                className="h-11 w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ANY}>
                                    {t('Any kind')}
                                </SelectItem>
                                {types.map((type) => (
                                    <SelectItem
                                        key={type.id}
                                        value={String(type.id)}
                                    >
                                        {type.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="relation-name">
                            {t('What is that called, seen from :name?', {
                                name: from,
                            })}
                        </Label>
                        <Input
                            id="relation-name"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className="h-11"
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="relation-inverse">
                            {t('And seen from :name?', { name: to })}
                        </Label>
                        <Input
                            id="relation-inverse"
                            value={form.data.inverse_name}
                            onChange={(event) =>
                                form.setData('inverse_name', event.target.value)
                            }
                            className="h-11"
                        />
                        <p className="cc-caption">
                            {t('Empty: it reads the same both ways.')}
                        </p>
                        <InputError message={form.errors.inverse_name} />
                    </div>
                    <Option
                        on={form.data.shares_knowledge}
                        title={t('Shares knowledge')}
                        caption={t(
                            'A question about one also uses what is known about the other, and no further.',
                        )}
                        onToggle={() =>
                            form.setData(
                                'shares_knowledge',
                                !form.data.shares_knowledge,
                            )
                        }
                    />
                    <DialogFooter className="gap-2 sm:justify-between">
                        {relation ? (
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11"
                                disabled={relation.count > 0}
                                title={
                                    relation.count > 0
                                        ? t('This is still in use.')
                                        : undefined
                                }
                                onClick={() =>
                                    router.delete(
                                        EntityRelationTypeController.destroy.url(
                                            relation.id,
                                        ),
                                        {
                                            preserveScroll: true,
                                            onSuccess: onClose,
                                        },
                                    )
                                }
                            >
                                {t('Remove')}
                            </Button>
                        ) : (
                            <span />
                        )}
                        <Button
                            type="submit"
                            className="h-11"
                            disabled={form.processing}
                        >
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Option({
    on,
    title,
    caption,
    onToggle,
}: {
    on: boolean;
    title: string;
    caption: string;
    onToggle: () => void;
}) {
    return (
        <div className="flex items-center justify-between gap-4 rounded-xl border-[1.5px] border-cc-border-strong px-4 py-3">
            <span className="flex flex-col gap-0.5">
                <span className="text-[14px] font-semibold">
                    <WithHowy text={title} />
                </span>
                <span className="cc-caption">{caption}</span>
            </span>
            <Switch on={on} label={title} onToggle={onToggle} />
        </div>
    );
}
