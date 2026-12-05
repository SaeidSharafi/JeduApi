<?php

declare(strict_types=1);

namespace App\Contracts\Provisioning;

use App\Models\Enrollment;
use App\Services\Provisioning\ProviderGrantSnapshot;

/**
 * A read-only view of the access a provider currently holds for an Enrollment.
 *
 * Implemented by adapters whose live provider state can be inspected without
 * mutating anything. A provider that cannot answer must return an unreachable
 * snapshot rather than guessing, so a transport failure is never reported as
 * drift.
 */
interface ReportsGrantedAccess
{
    public function inspectGrant(Enrollment $enrollment): ProviderGrantSnapshot;
}
