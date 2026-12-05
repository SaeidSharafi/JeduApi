<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

/**
 * What a live provider read could establish about one grant.
 *
 * `window` is null and `windowKnown` is false for every provider today: Moodle
 * membership exposes no enrolment dates and LMS Eight's active-course list
 * carries no window bounds. The fields exist so a provider that starts
 * returning bounds can fill them without changing callers, but the report must
 * not pretend a provider-side window is observable until then.
 *
 * `allowsAccess` is null when the provider did not answer or the answer is not
 * interpretable; callers treat that as `unknown`, never as drift.
 */
final readonly class ProviderGrantSnapshot
{
    public function __construct(
        public bool $reachable,
        public ?bool $allowsAccess,
        public ?AccessWindow $window,
        public bool $windowKnown,
    ) {}

    public static function unreachable(): self
    {
        return new self(
            reachable: false,
            allowsAccess: null,
            window: null,
            windowKnown: false,
        );
    }
}
