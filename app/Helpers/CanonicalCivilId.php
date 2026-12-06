<?php

declare(strict_types=1);

namespace App\Helpers;

final class CanonicalCivilId
{
    public static function normalize(?string $value): string
    {
        // Valid civil IDs contain ASCII letters and digits after folding.
        // Keep this in sync with the PostgreSQL jedu_canonical_civil_id function.
        return strtr(
            mb_trim(str_replace('-', '', PersianDigitHelper::toAscii($value))),
            'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
            'abcdefghijklmnopqrstuvwxyz',
        );
    }
}
