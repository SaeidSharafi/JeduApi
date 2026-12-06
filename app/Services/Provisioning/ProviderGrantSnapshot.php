<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

/**
 * What a live provider read could establish about one grant.
 *
 * Neither provider exposes its granted window bounds today (B1): Moodle's
 * membership read has no enrolment dates and LMS Eight's active-course list
 * carries none. The snapshot therefore only answers "does the provider still
 * allow this learner" — the window comparison uses the locally recorded grant.
 *
 * `allowsAccess` is null when the provider did not answer or the answer is not
 * interpretable; callers treat that as `unknown`, never as drift.
 */
final readonly class ProviderGrantSnapshot
{
    public function __construct(
        public bool $reachable,
        public ?bool $allowsAccess,
    ) {}

    public static function unreachable(): self
    {
        return new self(
            reachable: false,
            allowsAccess: null,
        );
    }
}
