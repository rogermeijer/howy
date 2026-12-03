<?php

namespace App\Concerns;

use App\Enums\EntityIdentifierKind;
use App\Facades\Tenancy;
use App\Models\Entity;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\Mailbox;
use App\Services\Knowledge\Entities\EntityNames;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What an entity, its type and what it is recognised by may be. Ids are looked
 * up through the models, so only the account's own count.
 */
trait EntityValidationRules
{
    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string|Closure>>
     */
    protected function entityRules(?Entity $entity = null): array
    {
        $typeId = $entity === null ? (int) request()->input('entity_type_id') : $entity->entity_type_id;

        return [
            'name' => ['required', 'string', 'max:160', function (string $attribute, mixed $value, Closure $fail) use ($entity, $typeId): void {
                $taken = Entity::query()
                    ->where('entity_type_id', $typeId)
                    ->where('normalized_name', EntityNames::normalize(is_string($value) ? $value : ''))
                    ->when($entity !== null, fn (Builder $query) => $query->whereKeyNot($entity->id))
                    ->exists();

                if ($taken) {
                    $fail(__('There is one with this name already.'));
                }
            }],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string|Closure>>
     */
    protected function newEntityRules(): array
    {
        return [
            'entity_type_id' => ['required', 'integer', $this->existsRule(EntityType::class)],
            ...$this->entityRules(),
            'aliases' => ['sometimes', 'array', 'list', 'max:20'],
            'aliases.*' => ['string', 'max:160', $this->aliasRule()],
        ];
    }

    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string|Closure>>
     */
    protected function identifierRules(): array
    {
        return [
            'kind' => ['required', Rule::enum(EntityIdentifierKind::class)->except([EntityIdentifierKind::Name])],
            'value' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                $kind = EntityIdentifierKind::tryFrom((string) request()->input('kind'));
                $value = is_string($value) ? trim($value) : '';

                match ($kind) {
                    EntityIdentifierKind::Alias => $this->aliasRule()($attribute, $value, $fail),
                    EntityIdentifierKind::EmailDomain => $this->checkDomain(EntityNames::identifier($kind, $value), $fail),
                    EntityIdentifierKind::EmailAddress => $this->checkAddress(Str::lower($value), $fail),
                    default => null,
                };
            }],
        ];
    }

    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string|Closure>>
     */
    protected function entityTypeRules(?EntityType $type = null): array
    {
        return [
            'name' => ['required', 'string', 'max:60', function (string $attribute, mixed $value, Closure $fail) use ($type): void {
                $taken = EntityType::query()
                    ->whereRaw('lower(name) = ?', [Str::lower(is_string($value) ? trim($value) : '')])
                    ->when($type !== null, fn (Builder $query) => $query->whereKeyNot($type->id))
                    ->exists();

                if ($taken) {
                    $fail(__('There is one with this name already.'));
                }
            }],
            'description' => ['nullable', 'string', 'max:500'],
            'identification' => ['nullable', 'string', 'max:1000'],
            'is_enabled' => ['required', 'boolean'],
            'ai_may_propose' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string|Closure>>
     */
    protected function relationTypeRules(?EntityRelationType $type = null): array
    {
        return [
            'name' => ['required', 'string', 'max:60', function (string $attribute, mixed $value, Closure $fail) use ($type): void {
                $taken = EntityRelationType::query()
                    ->whereRaw('lower(name) = ?', [Str::lower(is_string($value) ? trim($value) : '')])
                    ->when($type !== null, fn (Builder $query) => $query->whereKeyNot($type->id))
                    ->exists();

                if ($taken) {
                    $fail(__('There is one with this name already.'));
                }
            }],
            'inverse_name' => ['nullable', 'string', 'max:60'],
            'shares_knowledge' => ['required', 'boolean'],
            'from_entity_type_id' => ['nullable', 'integer', $this->existsRule(EntityType::class)],
            'to_entity_type_id' => ['nullable', 'integer', $this->existsRule(EntityType::class)],
        ];
    }

    /**
     * An id of the account's own.
     *
     * @param  class-string<EntityType>|class-string<Entity>  $model
     */
    protected function existsRule(string $model): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model): void {
            if (! is_numeric($value) || $model::query()->whereKey((int) $value)->doesntExist()) {
                $fail(__('This does not exist any more.'));
            }
        };
    }

    /**
     * Short is fine ("ML"), an address is not a name.
     */
    protected function aliasRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = is_string($value) ? trim($value) : '';

            if (mb_strlen($value) < (int) config('knowledge.entities.min_alias_chars')) {
                $fail(__('A name has at least :count characters.', ['count' => (int) config('knowledge.entities.min_alias_chars')]));
            } elseif (str_contains($value, '@')) {
                $fail(__('That is an address, not a name.'));
            }
        };
    }

    /**
     * A domain everyone uses, or our own, says nothing about who it is.
     */
    private function checkDomain(string $domain, Closure $fail): void
    {
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain) !== 1) {
            $fail(__(':value is not a domain.', ['value' => $domain]));
        } elseif (Mailbox::isPublicDomain($domain)) {
            $fail(__('Everyone uses this domain. Fill in one of their own, or a whole address.'));
        } elseif ($this->isOurs($domain)) {
            $fail(__('This is our own domain.'));
        }
    }

    private function checkAddress(string $address, Closure $fail): void
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            $fail(__(':value is not an email address.', ['value' => $address]));
        } elseif ($this->isOurs(Str::after($address, '@')) || Mailbox::query()->whereRaw('lower(email_address) = ?', [$address])->exists()) {
            $fail(__('This is one of our own addresses.'));
        }
    }

    private function isOurs(string $domain): bool
    {
        $domain = Str::lower($domain);

        return $domain === Str::lower((string) Tenancy::account()->domain)
            || (! Mailbox::isPublicDomain($domain) && Mailbox::query()->get(['email_address'])->contains(fn (Mailbox $mailbox): bool => Str::lower(Str::after($mailbox->email_address, '@')) === $domain));
    }
}
