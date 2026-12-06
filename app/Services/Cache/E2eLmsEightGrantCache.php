<?php

declare(strict_types=1);

namespace App\Services\Cache;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The shared, resettable LMS Eight grant store used only by the E2E fake.
 *
 * It is intentionally outside the application cache gateway: its keys are
 * fixture identities rather than registered application cache keys, and the
 * whole E2E store is flushed between scenarios.
 */
final class E2eLmsEightGrantCache
{
    public function get(string $key, mixed $default): mixed
    {
        return Cache::store('e2e')->get($key, $default);
    }

    /**
     * @param  Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>>  $change
     */
    public function change(string $key, Closure $change): void
    {
        $cache = Cache::store('e2e');

        $cache->lock($key.':write', 5)->block(2, static function () use ($cache, $key, $change): void {
            $cache->forever($key, $change($cache->get($key, [])));
        });
    }
}
