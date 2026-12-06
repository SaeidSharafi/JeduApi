<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatusEnum;

/**
 * The one derivation of an enrollment's access: its effective status, whether
 * it can be entered now, and — when it cannot — the reasons to report.
 *
 * `denialMessageKey` is null only for a granted enrollment or an impossible
 * window; `invalidWindow` marks the latter so entry surfaces can keep raising
 * the existing provider-level validation failure.
 */
final readonly class EnrollmentAccessDecision
{
    public function __construct(
        public EnrollmentStatusEnum $status,
        public bool $enterable,
        public ?string $denialMessageKey = null,
        public bool $invalidWindow = false,
    ) {}
}
