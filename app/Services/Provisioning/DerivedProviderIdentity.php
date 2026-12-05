<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\ProviderIdentity;
use App\Models\User;

/**
 * The identity of a provider that the shop itself names the learner at.
 *
 * The derivation always decides the key, and a recorded key that no longer
 * matches it is a manual action rather than a silent second account. The
 * provider's own learner id is reused when one was recorded, so a repeat
 * purchase never asks the provider to find-or-create the same person again.
 */
final class DerivedProviderIdentity
{
    public static function fromLearnerKey(User $user, ?ProviderIdentity $recorded, string $provider): ProviderIdentityData
    {
        return self::fromKey(LearnerKey::for($user), $recorded, $provider);
    }

    public static function fromKey(string $key, ?ProviderIdentity $recorded, string $provider): ProviderIdentityData
    {
        if ($recorded?->key !== null
            && $recorded->key_source === ProviderKeySourceEnum::DERIVED
            && $recorded->key !== $key
        ) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.provider_identity_drift', ['provider' => $provider])
            );
        }

        return new ProviderIdentityData(
            key: $key,
            externalId: $recorded?->external_id,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }
}
