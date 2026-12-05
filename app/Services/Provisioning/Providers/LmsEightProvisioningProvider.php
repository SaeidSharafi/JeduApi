<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Enums\ProviderKeySourceEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\DerivedProviderIdentity;
use App\Services\Provisioning\ProviderCapabilities;
use InvalidArgumentException;

/**
 * LMS Eight provisioning adapter.
 *
 * The provider has not published its API, so this adapter is registered but not
 * able to provision: while the integration is disabled or unconfigured the plan
 * keeps the provider out of dispatch, and an attempt only reaches this adapter
 * when somebody enabled the provider without the integration being connected.
 * In that case the attempt fails as unrecoverable with an explicit message, and
 * the deferred enrollments are re-provisioned after the API lands.
 *
 * Only the access window is declared as supported: the companion spec wires the
 * enrollment call and can then declare revocation, reconciliation and
 * idempotency from the published API's real behaviour.
 */
final readonly class LmsEightProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private LmsEightClientContract $lmsEight) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::LMS_EIGHT;
    }

    public function identityProvider(): string
    {
        return 'lms_eight';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            window: true,
            revocation: false,
            reconciliation: false,
            idempotentGrant: false,
        );
    }

    public function profileRequirements(): array
    {
        return ['civil_id', 'civil_id_type'];
    }

    public function resolveIdentity(User $user, ?ProviderIdentity $recorded = null): ProviderIdentityData
    {
        return DerivedProviderIdentity::fromLearnerKey($user, $recorded, 'lms_eight');
    }

    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ProviderIdentityData
    {
        if (! $reference instanceof LmsEightProvisioningReference) {
            throw new InvalidArgumentException('LMS Eight provisioning reference expected.');
        }

        return new ProviderIdentityData(
            key: DerivedProviderIdentity::fromLearnerKey($enrollment->customer, null, 'lms_eight')->key,
            externalId: (string) $reference->lms_user_id,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
    ): ProvisioningReference {
        if (! $this->lmsEight->isEnabled()) {
            throw new UnrecoverableProvisioningException('LMS Eight provider is disabled.');
        }

        $this->lmsEight->assertConfigured();

        // @todo wire the enrollment call once the provider publishes its API.
        throw new UnrecoverableProvisioningException(__('messages.provisioning.lms_eight_adapter_pending'));
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window): ProvisioningReference
    {
        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.reconciliation_not_supported')
        );
    }

    public function revoke(Enrollment $enrollment): array
    {
        throw new UnrecoverableProvisioningException(__('messages.provisioning.revocation_not_supported'));
    }
}
