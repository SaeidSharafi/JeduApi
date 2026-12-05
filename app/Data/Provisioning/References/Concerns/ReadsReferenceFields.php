<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References\Concerns;

use InvalidArgumentException;

/**
 * Reads a stored reference payload without ever accepting a silently dropped
 * or malformed identifier.
 */
trait ReadsReferenceFields
{
    /** @param array<string, mixed> $data */
    private static function requiredInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("Provisioning reference field [{$key}] must be a positive integer.");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException("Provisioning reference field [{$key}] must be a non-empty string.");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function optionalInt(array $data, string $key): ?int
    {
        if (! isset($data[$key])) {
            return null;
        }

        return self::requiredInt($data, $key);
    }

    /** @param array<string, mixed> $data */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Provisioning reference field [{$key}] must be a string or null.");
        }

        return mb_trim($value) === '' ? null : $value;
    }
}
