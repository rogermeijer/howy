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

    /**
     * Every run of one to a few words of a text, as names are compared.
     *
     * @return list<string>
     */
    public static function ngrams(string $text, int $maxWords): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($text)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $found = [];

        foreach (array_keys($words) as $start) {
            for ($length = 1; $length <= $maxWords && $start + $length <= count($words); $length++) {
                $found[implode(' ', array_slice($words, $start, $length))] = true;
            }
        }

        // PHP makes a number of an all-digit key.
        return array_map(strval(...), array_keys($found));
    }

    /**
     * What may be a code in a text: letters and digits together, at least one
     * digit ("P-2027-014").
     *
     * @return list<string>
     */
    public static function codes(string $text): array
    {
        preg_match_all('/(?<![\w@.])[\w][\w\/.-]{2,40}(?![\w@])/u', $text, $matches);

        return array_values(array_unique(array_map(
            fn (string $code): string => self::identifier(EntityIdentifierKind::Code, rtrim($code, '.-/')),
            array_filter($matches[0], fn (string $code): bool => preg_match('/\d/', $code) === 1),
        )));
    }

    /**
     * The domain of an address and those above it, the widest one last:
     * "jan@sales.acme.nl" is acme.nl's too.
     *
     * @return list<string>
     */
    public static function domainsOf(string $address): array
    {
        $parts = explode('.', Str::lower(Str::after($address, '@')));
        $domains = [];

        while (count($parts) >= 2) {
            $domains[] = implode('.', $parts);
            array_shift($parts);
        }

        return $domains;
    }

    /**
     * Words in capitals that may shorten a name ("ML").
     *
     * @return list<string>
     */
    public static function abbreviations(string $text): array
    {
        preg_match_all('/\b[A-Z]{2,6}\b/', Str::ascii($text), $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Whether an abbreviation fits a name: the first letters of its words, or
     * its first letter and others of it in order.
     */
    public static function shortens(string $abbreviation, string $name): bool
    {
        $words = explode(' ', self::normalize($name));
        $letters = Str::lower($abbreviation);

        if (implode('', array_map(fn (string $word): string => substr($word, 0, 1), $words)) === $letters) {
            return true;
        }

        $pattern = '/^'.implode('.*', array_map(preg_quote(...), str_split($letters))).'/';

        return preg_match($pattern, implode('', $words)) === 1;
    }
}
