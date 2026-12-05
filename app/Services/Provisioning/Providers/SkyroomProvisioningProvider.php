<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\SkyroomClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\SkyroomProvisioningReference;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProviderCapabilities;

final readonly class SkyroomProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private SkyroomClientContract $skyroom) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::SKYROOM;
    }

    public function capabilities(): ProviderCapabilities
    {
        // Re-granting finds the same user and re-adds it to the same room, so it
        // is idempotent; the provider exposes no window, revocation, or
        // reconciliation API.
        return new ProviderCapabilities(
            window: false,
            revocation: false,
            reconciliation: false,
            idempotentGrant: true,
        );
    }

    public function profileRequirements(): array
    {
        return [];
    }

    public function provision(Enrollment $enrollment, AccessWindow $window): ProvisioningReference
    {
        if (! $this->isApplicable($enrollment)) {
            throw new UnrecoverableProvisioningException('Skyroom provider is not applicable to this enrollment.');
        }
        if (! $this->skyroom->isEnabled()) {
            throw new UnrecoverableProvisioningException('Skyroom provider is disabled.');
        }

        $this->skyroom->assertConfigured();
        $roomId = data_get($enrollment->productDeliveryOption?->details_json, 'room_id');
        if (! is_int($roomId) && ! (is_string($roomId) && ctype_digit($roomId))) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.skyroom_room_id_missing')
            );
        }
        $roomId = (int) $roomId;
        if ($roomId < 1) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.skyroom_room_id_missing')
            );
        }

        $result        = $this->skyroom->findOrCreateUser($enrollment->customer);
        $skyroomUserId = $result['skyroom_user_id'] ?? null;
        if (! is_int($skyroomUserId) && ! (is_numeric($skyroomUserId) && (int) $skyroomUserId > 0)) {
            throw new UnrecoverableProvisioningException('Skyroom user reference is invalid.');
        }
        $skyroomUserId = (int) $skyroomUserId;
        $this->skyroom->addUserToRoom($roomId, $skyroomUserId);

        return new SkyroomProvisioningReference(
            room_id: $roomId,
            skyroom_user_id: $skyroomUserId,
        );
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

    private function isApplicable(Enrollment $enrollment): bool
    {
        return collect($enrollment->provisioning_plan['providers'] ?? [])->contains(
            fn (array $provider): bool => ($provider['provider'] ?? null) === $this->provider()->value
                && ($provider['applicable'] ?? false)                     === true
                && ($provider['readiness'] ?? null)                       === 'ready',
        );
    }
}
