<?php

namespace App\Enums;

/**
 * What an entity is recognised by. Domains and addresses are compared by Howy
 * itself and never sent to a model.
 */
enum EntityIdentifierKind: string
{
    /** Follows the entity's own name. */
    case Name = 'name';

    case Alias = 'alias';
    case EmailDomain = 'email_domain';
    case EmailAddress = 'email_address';
    case Code = 'code';

    public function isName(): bool
    {
        return in_array($this, [self::Name, self::Alias], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Name => __('Name'),
            self::Alias => __('Other name'),
            self::EmailDomain => __('Mail domain'),
            self::EmailAddress => __('Email address'),
            self::Code => __('Code'),
        };
    }
}
