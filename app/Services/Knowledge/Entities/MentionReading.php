<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\MentionAnswer;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityType;
use Illuminate\Support\Str;

/**
 * What a model made of the names in a text, held to what is known: it refers
 * only to what it was offered, makes no new one of a kind that has none, and
 * is only believed to be certain where something says who it is.
 */
class MentionReading
{
    /**
     * @param  array<mixed>  $mentions  as the model gave them
     * @return array<string, MentionDraft|null> by the model's id; null is about the whole organisation
     */
    public function resolve(array $mentions, EntityPrompt $prompt): array
    {
        $drafts = [];

        foreach ($mentions as $mention) {
            if (! is_array($mention)) {
                continue;
            }

            $id = trim((string) ($mention['id'] ?? ''));
            $text = Str::limit(trim(Str::squish(EntityPrompt::mask((string) ($mention['text'] ?? '')))), 150, '');

            if ($id !== '' && $text !== '') {
                $drafts[$id] = $this->draft($text, $mention, $prompt);
            }
        }

        return $drafts;
    }

    /**
     * @param  array<mixed>  $mention
     */
    private function draft(string $text, array $mention, EntityPrompt $prompt): ?MentionDraft
    {
        $type = $prompt->types[(string) ($mention['type'] ?? '')] ?? null;
        $reason = Str::limit(trim(EntityPrompt::mask((string) ($mention['reason'] ?? ''))), 500) ?: null;
        $context = Str::limit(trim(EntityPrompt::mask((string) ($mention['sentence'] ?? ''))), 400) ?: null;
        $candidate = $prompt->candidates[(string) ($mention['entity'] ?? '')] ?? null;
        $is = (string) ($mention['is'] ?? '');
        $role = ($mention['role'] ?? false) === true;

        // It is known whose role it is: then that is what it is called.
        if ($role && ($name = $this->nameOf($is, $mention, $candidate)) !== null) {
            [$text, $role] = [$name, false];
        }

        // Who was the client in one contract says nothing about the next.
        $before = $role ? null : $prompt->answered[EntityNames::normalize($text)] ?? null;
        $others = $this->alternatives($mention, $prompt);

        $make = fn (?MentionAnswer $suggestion, bool $certain = false, ?Entity $entity = null, ?string $name = null, array $aliases = []): MentionDraft => new MentionDraft(
            mention: $text,
            typeId: $entity->entity_type_id ?? $type?->id,
            suggestion: $suggestion,
            certain: $certain,
            entityId: $entity?->id,
            candidateIds: array_values(array_diff($others, array_filter([$entity?->id]))),
            newName: $name,
            newAliases: array_values(array_map(strval(...), $aliases)),
            reason: $reason,
            context: $context,
            role: $role,
        );

        // Asked before and answered that it is nothing to keep track of: not
        // asked again for the same name alone.
        if (in_array($before?->answer, [MentionAnswer::None, MentionAnswer::Own], true) && $candidate?->isRecognised() !== true && $is !== 'existing') {
            return null;
        }

        if ($is === 'own') {
            return null;
        }

        if ($is === 'existing' && $candidate !== null) {
            $certain = ($mention['certain'] ?? false) === true
                && ($candidate->isRecognised() || ($before?->entity_id === $candidate->entity->id && array_intersect($candidate->matched, ['thread', 'knowledge', 'identifier']) !== []));

            return $make(MentionAnswer::Existing, $certain, $candidate->entity);
        }

        if ($is === 'new') {
            return $this->fresh($text, $type, $mention, $make);
        }

        if ($is === 'outside') {
            // Someone said before what it is to us.
            return $before?->entity !== null ? $make(MentionAnswer::Existing, false, $before->entity) : $make(MentionAnswer::Outside);
        }

        // One it was offered but is not sure of, or nothing fits.
        return $candidate !== null ? $make(MentionAnswer::Existing, false, $candidate->entity) : $make(null);
    }

    /**
     * @param  array<mixed>  $mention
     */
    private function nameOf(string $is, array $mention, ?EntityCandidate $candidate): ?string
    {
        $name = match ($is) {
            'existing' => $candidate?->entity->name,
            'new' => Str::limit(Str::squish(EntityPrompt::mask((string) ($mention['new_name'] ?? ''))), 150, ''),
            default => null,
        };

        return $name === null || $name === '' ? null : $name;
    }

    /**
     * Said to be new: unless there is one by that name, or so like it that it
     * is probably meant.
     *
     * @param  array<mixed>  $mention
     * @param  callable(?MentionAnswer, bool, ?Entity, ?string, list<string>): MentionDraft  $make
     */
    private function fresh(string $text, ?EntityType $type, array $mention, callable $make): MentionDraft
    {
        $name = Str::limit(Str::squish(EntityPrompt::mask((string) ($mention['new_name'] ?? ''))), 150, '') ?: $text;
        $existing = $this->byName($name, $type) ?? $this->byName($text, $type);

        if ($existing !== null) {
            return $make(MentionAnswer::Existing, true, $existing, null, []);
        }

        $like = $this->like($name, $type);

        if ($like !== null) {
            return $make(MentionAnswer::Existing, false, $like, null, []);
        }

        // A kind that comes from elsewhere has no new ones.
        if ($type === null || ! $type->ai_may_propose) {
            return $make(null, false, null, null, []);
        }

        $aliases = array_values(array_unique(array_filter(
            array_map(fn (mixed $alias): string => Str::limit(Str::squish((string) $alias), 150, ''), (array) ($mention['aliases'] ?? [])),
            fn (string $alias): bool => mb_strlen($alias) >= (int) config('knowledge.entities.min_alias_chars')
                && ! str_contains($alias, '@')
                && EntityNames::normalize($alias) !== EntityNames::normalize($name),
        )));

        return $make(MentionAnswer::New, false, null, $name, array_slice($aliases, 0, 5));
    }

    private function byName(string $name, ?EntityType $type): ?Entity
    {
        $ids = EntityIdentifier::query()
            ->whereIn('kind', ['name', 'alias'])
            ->where('normalized_value', EntityNames::normalize($name))
            ->pluck('entity_id')
            ->unique();

        $entities = Entity::query()
            ->whereKey($ids)
            ->when($type !== null, fn ($query) => $query->where('entity_type_id', $type?->id))
            ->get();

        // A name several have says nothing by itself.
        return $entities->count() === 1 ? $entities->first() : null;
    }

    /**
     * Spelled so much alike that it is probably the same one.
     */
    private function like(string $name, ?EntityType $type): ?Entity
    {
        $normalized = EntityNames::normalize($name);
        $best = null;
        $score = (float) config('knowledge.entities.similar_entity') * 100;

        $entities = Entity::query()
            ->when($type !== null, fn ($query) => $query->where('entity_type_id', $type?->id))
            ->whereRaw('left(normalized_name, 1) = ?', [mb_substr($normalized, 0, 1)])
            ->get();

        foreach ($entities as $entity) {
            similar_text($normalized, $entity->normalized_name, $percent);

            if ($percent >= $score) {
                [$best, $score] = [$entity, $percent];
            }
        }

        return $best;
    }

    /**
     * @param  array<mixed>  $mention
     * @return list<int>
     */
    private function alternatives(array $mention, EntityPrompt $prompt): array
    {
        $ids = array_map(
            fn (mixed $key): ?int => ($prompt->candidates[(string) $key] ?? null)?->entity->id,
            [(string) ($mention['entity'] ?? ''), ...(array) ($mention['alternatives'] ?? [])],
        );

        return array_slice(array_values(array_unique(array_filter($ids))), 0, 4);
    }
}
