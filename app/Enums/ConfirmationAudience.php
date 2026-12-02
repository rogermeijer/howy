<?php

namespace App\Enums;

/**
 * Who a step that needs confirming is put to.
 */
enum ConfirmationAudience: string
{
    /** The account's administrators. */
    case Admins = 'admins';

    /** One person, by their email address. */
    case Person = 'person';
}
