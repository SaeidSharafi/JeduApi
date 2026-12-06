<?php

declare(strict_types=1);

namespace App\Services\Cache;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Single-flight lock on the configured rate-limiter cache store.
 *
 * Rate limiting is coordination, not value storage, so it deliberately does not
 * go through {@see \App\Contracts\Cache\CacheStore}. It lives in the cache
 * module because selecting the `cache.limiter` store is cache wiring.
 */
final class ProviderRateLimitLock
{
    public function get(string $name, Closure $callback): mixed
    {
        return Cache::store(config('cache.limiter'))
            ->lock($name, 5)
            ->get($callback);
    }
}
