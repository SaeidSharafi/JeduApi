<?php

declare(strict_types=1);

namespace App\Contracts\Provisioning;

use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProviderCapabilities;

interface ProvisioningProvider
{
    public function provider(): ProvisioningProviderEnum;

    /**
     * The provider's real abilities, declared as data.
     */
    public function capabilities(): ProviderCapabilities;

    /**
     * The User profile fields that must be present before this provider is
     * called.
     *
     * @return list<string>
     */
    public function profileRequirements(): array;

    public function provision(Enrollment $enrollment, AccessWindow $window): ProvisioningReference;

    /**
     * Move an existing grant onto a new window or lifecycle.
     *
     * Adapters that declare `reconciliation: false` throw instead.
     *
     * @param  array<string, mixed>  $context
     */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window): ProvisioningReference;

    /**
     * Remove every external provider access granted for the Enrollment.
     *
     * Adapters that declare `revocation: false` throw instead; shared code asks
     * `capabilities()` rather than detecting the adapter by type.
     *
     * @return array<string, mixed>
     */
    public function revoke(Enrollment $enrollment): array;
}
