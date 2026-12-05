<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\SpotPlayerClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProviderCapabilities;

final readonly class SpotPlayerProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private SpotPlayerClientContract $spotPlayer) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::SPOTPLAYER;
    }

    /**
     * SpotPlayer issues licences to the shop rather than accounts to the
     * learner, so there is no provider identity to record or reuse.
     */
    public function identityProvider(): ?string
    {
        return null;
    }

    public function capabilities(): ProviderCapabilities
    {
        // Each call issues a new licence, so a repeated grant is not known to be
        // idempotent; no window, revocation, or reconciliation API exists.
        return new ProviderCapabilities(
            window: false,
            revocation: false,
            reconciliation: false,
            idempotentGrant: false,
        );
    }

    public function profileRequirements(): array
    {
        return [];
    }

    public function resolveIdentity(User $user, ?ProviderIdentity $recorded = null): ?ProviderIdentityData
    {
        return null;
    }

    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ?ProviderIdentityData
    {
        return null;
    }

    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
        ?string $requestId = null,
    ): ProvisioningReference {
        if (! $this->spotPlayer->isEnabled()) {
            throw new UnrecoverableProvisioningException('SpotPlayer provider is disabled.');
        }

        $this->spotPlayer->assertConfigured();
        $enrollment = $enrollment->fresh(['customer', 'productDeliveryOption']);
        if (! $enrollment || ! $this->isApplicable($enrollment)) {
            throw new UnrecoverableProvisioningException('SpotPlayer provider is not applicable to this enrollment.');
        }
        $spotId = data_get($enrollment->productDeliveryOption?->details_json, 'spot_id');
        if (! is_string($spotId) || $spotId === '') {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.spotplayer_spot_id_missing'));
        }

        try {
            $result = $this->spotPlayer->issueLicense($spotId, $enrollment->customer);
        } catch (RecoverableProvisioningException $exception) {
            throw new UnrecoverableProvisioningException(
                'SpotPlayer licence outcome is ambiguous; manual verification required.',
                0,
                $exception,
                array_merge($exception->metaData, ['ambiguous_outcome' => true]),
            );
        }

        $licenseKey = data_get($result, 'license_key');
        if (! is_string($licenseKey) || mb_trim($licenseKey) === '') {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.provider_reference_missing', ['provider' => $this->provider()->value])
            );
        }

        $playerUrl = data_get($result, 'player_url');

        return new SpotPlayerProvisioningReference(
            spot_id: $spotId,
            license_key: $licenseKey,
            player_url: is_string($playerUrl) ? $playerUrl : null,
        );
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window, ?string $requestId = null): ProvisioningReference
    {
        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.reconciliation_not_supported')
        );
    }

    public function revoke(Enrollment $enrollment, ?string $requestId = null): array
    {
        throw new UnrecoverableProvisioningException(__('messages.provisioning.revocation_not_supported'));
    }

    private function isApplicable(Enrollment $enrollment): bool
    {
        return collect($enrollment->provisioning_plan['providers'] ?? [])->contains(
            fn (array $provider): bool => ($provider['provider'] ?? null) === $this->provider()->value
                && ($provider['applicable'] ?? false)                     === true,
        );
    }
}
