<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Enums\ProvisioningProviderEnum;
use App\Models\ProvisioningAttempt;
use Closure;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Enforces the LMS Eight per-key request budget where the call is made.
 *
 * Pacing the backfill command would not work: each dispatched job performs its
 * own HTTP calls, possibly in parallel. One shared limiter key therefore covers
 * purchases, reconciliations, revocations and the bulk backfill, so a backfill
 * cannot exhaust the provider key on its own.
 */
final class ProviderRateLimit
{
    public const string KEY = 'provisioning:lms-eight';

    public function __construct(
        private readonly int $perMinute = 60,
        private readonly int $releaseAfter = 60,
    ) {}

    public function handle(object $job, Closure $next): mixed
    {
        $attemptId = $job->attemptId ?? null;
        if (! is_int($attemptId)) {
            return $next($job);
        }

        $provider = ProvisioningAttempt::query()->find($attemptId)?->provider;
        if ($provider !== ProvisioningProviderEnum::LMS_EIGHT) {
            return $next($job);
        }

        $result = RateLimiter::attempt(
            self::KEY,
            $this->perMinute,
            static fn (): mixed => $next($job),
            60,
        );

        if ($result === false) {
            $job->release($this->releaseAfter);

            return null;
        }

        return $result;
    }
}
