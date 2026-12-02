<?php

namespace App\Services\Runs;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Why something went wrong, as whoever looks may see it. A run keeps what was
 * thrown; what that says of the AI behind Howy is for super-admins only.
 */
class RunError
{
    private const string ABOUT_AI = '/\bAI provider\b|openai|anthropic|api[ _-]?key/i';

    public static function shown(?string $error): ?string
    {
        return $error !== null && self::isHidden($error) ? (string) __('Processing failed.') : $error;
    }

    public static function isHidden(string $text): bool
    {
        $user = Auth::user();

        return preg_match(self::ABOUT_AI, $text) === 1 && ! ($user instanceof User && $user->isSuperAdmin());
    }
}
