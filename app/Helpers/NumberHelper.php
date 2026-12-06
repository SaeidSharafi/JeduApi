<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Small numeric conversions shared by the panel and the provider sync job, so a
 * nullable provider percentage is read the same way everywhere.
 */
final class NumberHelper
{
    public static function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
