<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Holds texts against the names and identifiers of a set of entities without a
 * query each: for going through everything that is known.
 */
class EntityMatcher
{
    /** @var array<string, array<int, string>> by kind-of-comparison and value: entity id => as written */
    private array $names = [];

    /** @var array<string, list<int>> */
    private array $domains = [];

    /** @var array<string, list<int>> */
    private array $addresses = [];

    /** @var array<string, list<int>> */
    private array $codes = [];

    /**
     * @param  Collection<int, Entity>  $entities  with their identifiers
     */
    public function __construct(public readonly Collection $entities)
    {
        foreach ($entities as $entity) {
            foreach ($entity->identifiers as $identifier) {
                $this->add($entity, $identifier);
            }
        }
    }

    private function add(Entity $entity, EntityIdentifier $identifier): void
    {
        $value = $identifier->normalized_value;

        match ($identifier->kind) {
            EntityIdentifierKind::Name, EntityIdentifierKind::Alias => $this->names[$value][$entity->id] = $identifier->value,
            EntityIdentifierKind::EmailDomain => $this->domains[$value][] = $entity->id,
            EntityIdentifierKind::EmailAddress => $this->addresses[$value][] = $entity->id,
            EntityIdentifierKind::Code => $this->codes[$value][] = $entity->id,
        };
    }

    /**
     * @param  list<string>  $addresses
     * @return array<int, array{how: 'identifier'|'name', as: string}> by entity id
     */
    public function match(string $text, array $addresses = []): array
    {
        $found = [];

        foreach ($addresses as $address) {
            $address = Str::lower($address);

            foreach ([...$this->only($this->addresses[$address] ?? []), ...array_merge(...array_map(fn (string $domain): array => $this->only($this->domains[$domain] ?? []), EntityNames::domainsOf($address)))] as $id) {
                $found[$id] = ['how' => 'identifier', 'as' => $address];
            }
        }

        foreach (EntityNames::codes($text) as $code) {
            foreach ($this->only($this->codes[$code] ?? []) as $id) {
                $found[$id] = ['how' => 'identifier', 'as' => $code];
            }
        }

        foreach (EntityNames::ngrams($text, (int) config('knowledge.entities.ngram_max_words')) as $name) {
            foreach ($this->names[$name] ?? [] as $id => $written) {
                if (isset($found[$id]) || (mb_strlen($name) <= 3 && preg_match('/\b'.preg_quote(Str::upper($written), '/').'\b/u', $text) !== 1)) {
                    continue;
                }

                $found[$id] = ['how' => 'name', 'as' => $written];
            }
        }

        return $found;
    }

    /**
     * What several share says nothing about which.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function only(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return count($ids) === 1 ? $ids : [];
    }
}
