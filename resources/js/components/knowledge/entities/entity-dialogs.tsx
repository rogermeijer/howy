import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import EntityController from '@/actions/App/Http/Controllers/Knowledge/EntityController';
import EntityIdentifierController from '@/actions/App/Http/Controllers/Knowledge/EntityIdentifierController';
import EntityRelationController from '@/actions/App/Http/Controllers/Knowledge/EntityRelationController';
import InputError from '@/components/input-error';
import { EntityPicker } from '@/components/knowledge/entities/entity-picker';
import { Button } from '@/components/ui/button';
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
import type { EntityDetail, EntityOption, EntityRelationOption } from '@/types';

type Base = { open: boolean; onOpenChange: (open: boolean) => void };

/** Add one, or change the name and description of one (with `entity`). */
export function EntityFormDialog({
    open,
    onOpenChange,
    entity,
    types,
    typeId,
}: Base & {
    entity?: EntityDetail;
    types?: { id: number; name: string }[];
    typeId?: number | null;
}) {
    const t = useTranslations();
    const form = useForm({
        entity_type_id: String(typeId ?? types?.[0]?.id ?? ''),
        name: entity?.name ?? '',
        description: entity?.description ?? '',
        aliases: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (entity) {
            form.transform(({ name, description }) => ({ name, description }));
            form.submit(EntityController.update(entity.id), {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
            });

            return;
        }

        form.transform((data) => ({
            ...data,
            entity_type_id: Number(data.entity_type_id),
            aliases: data.aliases
                .split(',')
                .map((alias) => alias.trim())
                .filter(Boolean),
        }));
        form.submit(EntityController.store(), {
            onSuccess: () => onOpenChange(false),
        });
    };

    const aliasError = Object.entries(form.errors).find(([key]) =>
        key.startsWith('aliases'),
    )?.[1];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[500px]">
                <DialogTitle className="cc-subtitle">
                    {entity ? t('Change') : t('Add')}
                </DialogTitle>
                <DialogDescription className="sr-only">
                    {entity ? t('Change') : t('Add')}
                </DialogDescription>
                <form onSubmit={submit} className="flex flex-col gap-5">
                    {!entity && types && types.length > 1 && (
                        <div className="grid gap-2">
                            <Label htmlFor="entity-type">{t('Kind')}</Label>
                            <Select
                                value={form.data.entity_type_id}
                                onValueChange={(value) =>
                                    form.setData('entity_type_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="entity-type"
                                    className="h-11 w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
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
                            <InputError message={form.errors.entity_type_id} />
                        </div>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="entity-name">{t('Name')}</Label>
                        <Input
                            id="entity-name"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className="h-11"
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    {!entity && (
                        <div className="grid gap-2">
                            <Label htmlFor="entity-aliases">
                                {t('Other names')}
                            </Label>
                            <Input
                                id="entity-aliases"
                                value={form.data.aliases}
                                onChange={(event) =>
                                    form.setData('aliases', event.target.value)
                                }
                                className="h-11"
                            />
                            <p className="cc-caption">
                                {t(
                                    'A short form, for one. Separate them with a comma.',
                                )}
                            </p>
                            <InputError message={aliasError} />
                        </div>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="entity-description">
                            {t('Description')}
                        </Label>
                        <Textarea
                            id="entity-description"
                            value={form.data.description}
                            onChange={(event) =>
                                form.setData('description', event.target.value)
                            }
                            rows={3}
                        />
                        <InputError message={form.errors.description} />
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
                            {entity ? t('Save') : t('Add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Something it is recognised by. */
export function IdentifierDialog({
    open,
    onOpenChange,
    entityId,
    kinds,
}: Base & {
    entityId: number;
    kinds: { value: string; label: string }[];
}) {
    const t = useTranslations();
    const form = useForm({ kind: kinds[0]?.value ?? 'alias', value: '' });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                <DialogTitle className="cc-subtitle">
                    {t('How it is recognised')}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t(
                        'Domains and addresses are compared by Howy itself and never sent to the AI model.',
                    )}
                </DialogDescription>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.submit(
                            EntityIdentifierController.store(entityId),
                            {
                                preserveScroll: true,
                                onSuccess: () => {
                                    form.reset('value');
                                    onOpenChange(false);
                                },
                            },
                        );
                    }}
                    className="flex flex-col gap-5"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="identifier-kind">{t('Kind')}</Label>
                        <Select
                            value={form.data.kind}
                            onValueChange={(value) =>
                                form.setData('kind', value)
                            }
                        >
                            <SelectTrigger
                                id="identifier-kind"
                                className="h-11 w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {kinds.map((kind) => (
                                    <SelectItem
                                        key={kind.value}
                                        value={kind.value}
                                    >
                                        {kind.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.kind} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="identifier-value">{t('Value')}</Label>
                        <Input
                            id="identifier-value"
                            value={form.data.value}
                            onChange={(event) =>
                                form.setData('value', event.target.value)
                            }
                            className="h-11"
                            required
                        />
                        <InputError message={form.errors.value} />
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
                            {t('Add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** What it has to do with another one: how, then with whom. */
export function RelationDialog({
    open,
    onOpenChange,
    entity,
    options,
}: Base & {
    entity: EntityDetail;
    options: EntityRelationOption[];
}) {
    const t = useTranslations();
    const [index, setIndex] = useState('0');
    const [picking, setPicking] = useState(false);
    const [other, setOther] = useState<EntityOption | null>(null);
    const [error, setError] = useState<string | undefined>();
    const option = options[Number(index)];

    const save = () => {
        if (!option || !other) {
            return;
        }

        router.post(
            EntityRelationController.store.url(entity.id),
            {
                entity_relation_type_id: option.id,
                inverse: option.inverse,
                entity_id: other.id,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOther(null);
                    onOpenChange(false);
                },
                onError: (errors) => setError(errors.entity_id),
            },
        );
    };

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                    <DialogTitle className="cc-subtitle">
                        {t('Add a relation')}
                    </DialogTitle>
                    <DialogDescription className="cc-caption">
                        {option?.sharesKnowledge
                            ? t(
                                  'This relation shares knowledge: an answer about one may use what is known about the other.',
                              )
                            : t('This relation shares no knowledge.')}
                    </DialogDescription>
                    <div className="grid gap-2">
                        <Label htmlFor="relation-type">
                            {t('Which relation?')}
                        </Label>
                        <Select
                            value={index}
                            onValueChange={(value) => {
                                setIndex(value);
                                setOther(null);
                                setError(undefined);
                            }}
                        >
                            <SelectTrigger
                                id="relation-type"
                                className="h-11 w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {options.map((item, at) => (
                                    <SelectItem key={at} value={String(at)}>
                                        {item.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="flex flex-col gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 justify-start"
                            onClick={() => setPicking(true)}
                        >
                            {other ? other.name : t('Choose who or what')}
                        </Button>
                        <InputError message={error} />
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" className="h-11">
                                {t('Cancel')}
                            </Button>
                        </DialogClose>
                        <Button
                            className="h-11"
                            disabled={!other}
                            onClick={save}
                        >
                            {t('Add')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <EntityPicker
                open={picking}
                onOpenChange={setPicking}
                title={t('Choose who or what')}
                typeId={option?.typeId ?? null}
                exceptId={entity.id}
                onPick={(entity) => {
                    setOther(entity);
                    setPicking(false);
                }}
            />
        </>
    );
}

/** Two that turn out to be one: this one goes into the other. */
export function MergeDialog({
    open,
    onOpenChange,
    entity,
}: Base & { entity: EntityDetail }) {
    const t = useTranslations();
    const [target, setTarget] = useState<EntityOption | null>(null);

    if (open && target === null) {
        return (
            <EntityPicker
                open
                onOpenChange={onOpenChange}
                title={t('Which one is the same as :name?', {
                    name: entity.name,
                })}
                typeId={entity.type.id}
                exceptId={entity.id}
                onPick={setTarget}
            />
        );
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                setTarget(null);
                onOpenChange(value);
            }}
        >
            <DialogContent className="rounded-2xl bg-cc-panel p-7 sm:max-w-[460px]">
                <DialogTitle className="cc-subtitle">
                    {t('Merge :source into :target?', {
                        source: entity.name,
                        target: target?.name ?? '',
                    })}
                </DialogTitle>
                <DialogDescription className="cc-caption">
                    {t(
                        'Everything about :source goes to :target, and its name becomes another name of it. This cannot be undone.',
                        { source: entity.name, target: target?.name ?? '' },
                    )}
                </DialogDescription>
                <DialogFooter className="gap-2">
                    <Button
                        variant="outline"
                        className="h-11"
                        onClick={() => {
                            setTarget(null);
                            onOpenChange(false);
                        }}
                    >
                        {t('Cancel')}
                    </Button>
                    <Button
                        className="h-11"
                        onClick={() =>
                            router.post(EntityController.merge.url(entity.id), {
                                target_id: target?.id,
                            })
                        }
                    >
                        {t('Merge')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
