<?php

declare(strict_types=1);

namespace App\Data\Integrations;

use Spatie\LaravelData\Data;

/**
 * A one-time LMS Eight SSO entry URL and the instant it expires.
 *
 * `expires_at` is the provider's operational instant (UTC ISO-8601), not a
 * Jalali calendar date: the ticket TTL is measured in seconds, not days.
 */
final class LmsEightLoginUrlData extends Data
{
    public function __construct(
        public string $url,
        public string $expires_at,
    ) {}
}
