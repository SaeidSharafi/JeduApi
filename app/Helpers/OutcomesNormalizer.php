<?php

declare(strict_types=1);

namespace App\Helpers;

final class OutcomesNormalizer
{
    private const MAX_OUTCOMES = 100;

    /** @return list<string> */
    public static function normalize(mixed $value): array
    {
        if (is_array($value) && array_key_exists('outcomes', $value)) {
            $value = $value['outcomes'];
        } elseif (is_array($value) && ! array_is_list($value)) {
            $numbered = [];
            foreach ($value as $key => $item) {
                if (preg_match('/^outcome(\d+)$/', (string) $key, $matches) === 1) {
                    $numbered[(int) $matches[1]] = $item;
                }
            }
            ksort($numbered);
            $value = array_values($numbered);
        }

        if (! is_array($value)) {
            return [];
        }

        $outcomes = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }
            $item = mb_trim($item);
            if ($item === '' || in_array($item, $outcomes, true)) {
                continue;
            }
            $outcomes[] = $item;
            if (count($outcomes) >= self::MAX_OUTCOMES) {
                break;
            }
        }

        return $outcomes;
    }
}
