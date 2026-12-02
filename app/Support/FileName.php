<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * A file name someone else made up, as it can be shown and downloaded: no
 * folders, no control characters, and none of the invisible ones that turn
 * text around ("factuur[U+202E]fdp.exe" shows as "factuurexe.pdf").
 */
class FileName
{
    private const int MAX_LENGTH = 200;

    public static function clean(string $name): string
    {
        $name = str_replace(['/', '\\'], '-', mb_scrub($name));
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $name), ' .');

        if ($name === '') {
            return 'attachment';
        }

        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        $extension = Str::limit(pathinfo($name, PATHINFO_EXTENSION), 20, '');

        return mb_substr($name, 0, self::MAX_LENGTH - mb_strlen($extension) - 1).($extension !== '' ? '.'.$extension : '');
    }
}
