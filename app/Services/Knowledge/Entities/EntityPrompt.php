<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityStatus;
use App\Enums\MentionAnswer;
use App\Models\EntityIdentifier;
use App\Models\EntityMention;
use App\Models\EntityType;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a model is told of the kinds an account keeps track of, the ones a text
 * may be about, and what people said before of names in it. Every one of them
 * has an id to refer to; domains, addresses and codes are left out.
 */
final readonly class EntityPrompt
{
    /**
     * @param  array<string, EntityType>  $types  by the id the model sees
     * @param  array<string, EntityCandidate>  $candidates
     * @param  array<string, EntityMention>  $answered  the last answer, by the name as it is compared
     */
    private function __construct(
        public array $types,
        public array $candidates,
        public array $answered,
        private string $answers,
    ) {}

    /**
     * Null when there is nothing to recognise: switched off, or no kind is.
     *
     * @param  callable(): list<EntityCandidate>  $candidates
     */
    public static function for(callable $candidates, string $text): ?self
    {
        if (! EntityAwareness::enabled()) {
            return null;
        }

        $types = EntityType::query()->where('is_enabled', true)->orderBy('sort_order')->orderBy('name')->get();

        if ($types->isEmpty()) {
            return null;
        }

        $byKey = [];

        foreach ($types->values() as $index => $type) {
            $byKey['T'.($index + 1)] = $type;
        }

        $found = [];

        foreach ($candidates() as $index => $candidate) {
            $found['K'.($index + 1)] = $candidate;
        }

        [$answered, $lines] = self::answered($text);

        return new self($byKey, $found, $answered, $lines);
    }

    public function blocks(): string
    {
        $types = [];

        foreach ($this->types as $key => $type) {
            $types[] = "  <type id=\"{$key}\" name=\"".e($type->name).'"'.($type->ai_may_propose ? ' new="allowed"' : '').'>'
                .self::mask(trim($type->description.($type->identification === null ? '' : ' How to spot it: '.$type->identification))).'</type>';
        }

        $entities = [];

        foreach ($this->candidates as $key => $candidate) {
            $entity = $candidate->entity;
            $names = $entity->identifiers
                ->filter(fn (EntityIdentifier $identifier): bool => $identifier->kind === EntityIdentifierKind::Alias)
                ->pluck('value')
                ->implode(', ');
            $type = array_search($entity->entity_type_id, array_map(fn (EntityType $type): int => $type->id, $this->types), true);

            $entities[] = "  <entity id=\"{$key}\" type=\"{$type}\" name=\"".e(self::mask($entity->name)).'"'
                .($names === '' ? '' : ' also="'.e(self::mask($names)).'"')
                .' matched="'.implode(' ', $candidate->matched).'"'
                .($entity->status === EntityStatus::Archived ? ' archived="true"' : '').'>'
                .self::mask(implode("\n", array_filter([$entity->description, ...array_map(fn (string $fact): string => '- '.$fact, $candidate->facts)])))
                .'</entity>';
        }

        return implode("\n\n", array_filter([
            "<entity_types>\n".implode("\n", $types)."\n</entity_types>",
            $entities === [] ? null : "<entities>\n".implode("\n", $entities)."\n</entities>",
            $this->answers === '' ? null : "<answered>\n{$this->answers}\n</answered>",
        ]));
    }

    /**
     * Addresses are never sent, wherever they are written down.
     */
    public static function mask(string $text): string
    {
        return (string) preg_replace('/[^\s<>@]+@[^\s<>@]+\.[a-z]{2,}/i', '[email]', $text);
    }

    /**
     * What people said before of names that are in the text.
     *
     * @return array{array<string, EntityMention>, string}
     */
    private static function answered(string $text): array
    {
        $names = EntityNames::ngrams(mb_substr($text, 0, 60000), (int) config('knowledge.entities.ngram_max_words'));
        $mentions = new Collection;

        foreach (array_chunk($names, 2000) as $chunk) {
            $mentions = $mentions->concat(EntityMention::query()
                ->with('entity')
                ->whereNotNull('settled_at')
                ->whereNotNull('resolved_by_user_id')
                ->whereIn('normalized_mention', $chunk)
                ->get());
        }

        $last = [];
        $lines = [];

        foreach ($mentions->groupBy('normalized_mention') as $name => $group) {
            /** @var EntityMention $latest */
            $latest = $group->sortByDesc('id')->first();

            $is = match ($latest->answer) {
                MentionAnswer::Existing, MentionAnswer::New => $latest->entity?->name,
                MentionAnswer::Own => 'our own organisation',
                MentionAnswer::Outside => 'does not belong here',
                MentionAnswer::None => 'not one of these',
                default => null,
            };

            if ($is === null) {
                continue;
            }

            $last[(string) $name] = $latest;
            $same = $group->filter(fn (EntityMention $mention): bool => $mention->answer === $latest->answer && $mention->entity_id === $latest->entity_id)->count();
            $lines[] = '  <mention text="'.e(self::mask($latest->mention)).'" is="'.e(self::mask($is))."\" times=\"{$same}\"".($same < $group->count() ? ' other_answers="true"' : '').'/>';
        }

        return [$last, implode("\n", $lines)];
    }
}
