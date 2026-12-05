<?php

declare(strict_types=1);

namespace App\Contracts\Provisioning;

use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;

interface ProvisioningProvider
{
    public function provider(): ProvisioningProviderEnum;

    public function supportsAccessReconciliation(): bool;

    /**
     * @return array<string, mixed> Canonical safe references only.
     */
    public function provision(Enrollment $enrollment, AccessWindow $window): array;
}
