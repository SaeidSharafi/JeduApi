<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;

/**
 * LMS Eight provisioning adapter.
 *
 * The provider has not published its API, so this adapter is registered but not
 * able to provision: while the integration is disabled or unconfigured the plan
 * keeps the provider out of dispatch, and an attempt only reaches this adapter
 * when somebody enabled the provider without the integration being connected.
 * In that case the attempt fails as unrecoverable with an explicit message, and
 * the deferred enrollments are re-provisioned after the API lands.
 */
final readonly class LmsEightProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private LmsEightClientContract $lmsEight) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::LMS_EIGHT;
    }

    public function supportsAccessReconciliation(): bool
    {
        return false;
    }

    public function provision(Enrollment $enrollment, AccessWindow $window): array
    {
        if (! $this->lmsEight->isEnabled()) {
            throw new UnrecoverableProvisioningException('LMS Eight provider is disabled.');
        }

        $this->lmsEight->assertConfigured();

        // @todo wire the enrollment call once the provider publishes its API.
        throw new UnrecoverableProvisioningException(__('messages.provisioning.lms_eight_adapter_pending'));
    }
}
