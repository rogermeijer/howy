<?php

namespace App\Enums;

/**
 * Where a step that needs confirming is put to them.
 */
enum ConfirmationChannel: string
{
    case App = 'app';
    case Mail = 'mail';
}
