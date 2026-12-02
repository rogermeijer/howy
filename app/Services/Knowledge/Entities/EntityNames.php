<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use Illuminate\Support\Str;

/**
 * How names and identifiers are compared: without accents, capitals,
 * punctuation or a legal form, so "Halte Live B.V." and "halte live" are one.
 */
class EntityNames
{
    public static function normalize(string $name): string
    {
        $plain = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name))));

        /** @var list<string> $suffixes */
        $suffixes = config('knowledge.entities.legal_suffixes');

        foreach ($suffixes as $suffix) {
            if (str_ends_with($plain, ' '.$suffix)) {
                $plain = trim(substr($plain, 0, -strlen($suffix)));
            }
        }

        // A name in a script without a Latin form is compared as it is.
        return $plain !== '' ? $plain : Str::lower(Str::squish($name));
    }

    /**
     * An identifier as it is stored to compare with.
     */
    public static function identifier(EntityIdentifierKind $kind, string $value): string
    {
        return match ($kind) {
            EntityIdentifierKind::Name, EntityIdentifierKind::Alias => self::normalize($value),
            EntityIdentifierKind::EmailDomain => ltrim(Str::lower(trim($value)), '@'),
            EntityIdentifierKind::EmailAddress => Str::lower(trim($value)),
            EntityIdentifierKind::Code => Str::upper((string) preg_replace('/\s+/', '', $value)),
        };
    }
}
