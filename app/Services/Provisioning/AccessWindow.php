<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use Carbon\CarbonImmutable;

/**
 * The period an Enrollment grants at a provider.
 *
 * Boundaries are day-granular in Asia/Tehran; providers receive the window as
 * UTC unix instants through the timestamp accessors. A null end means unlimited
 * access, so no end instant is sent.
 */
final readonly class AccessWindow
{
    public function __construct(
        public ?CarbonImmutable $start,
        public ?CarbonImmutable $end,
    ) {
        if ($start !== null && $end !== null && $end->lessThan($start)) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.invalid_access_window')
            );
        }
    }

    public function isUnlimited(): bool
    {
        return $this->end === null;
    }

    public function startTimestamp(): ?int
    {
        return $this->start?->utc()->getTimestamp();
    }

    public function endTimestamp(): ?int
    {
        return $this->end?->utc()->getTimestamp();
    }
}
