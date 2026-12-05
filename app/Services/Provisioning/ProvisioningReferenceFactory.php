<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\ImsProvisioningReference;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Data\Provisioning\References\MoodleQuizProvisioningReference;
use App\Data\Provisioning\References\SkyroomProvisioningReference;
use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Enums\ProvisioningProviderEnum;

/**
 * Rebuilds the typed reference that belongs to a provider.
 *
 * The only thing shared code needs to know about a provider's reference is
 * which type carries it; the field list lives in that type's `fromArray()` and
 * is never repeated here.
 */
final readonly class ProvisioningReferenceFactory
{
    /** @param array<string, mixed> $data */
    public static function fromArray(ProvisioningProviderEnum $provider, array $data): ProvisioningReference
    {
        return match ($provider) {
            ProvisioningProviderEnum::MOODLE      => MoodleProvisioningReference::fromArray($data),
            ProvisioningProviderEnum::MOODLE_QUIZ => MoodleQuizProvisioningReference::fromArray($data),
            ProvisioningProviderEnum::IMS         => ImsProvisioningReference::fromArray($data),
            ProvisioningProviderEnum::SKYROOM     => SkyroomProvisioningReference::fromArray($data),
            ProvisioningProviderEnum::SPOTPLAYER  => SpotPlayerProvisioningReference::fromArray($data),
            ProvisioningProviderEnum::LMS_EIGHT   => LmsEightProvisioningReference::fromArray($data),
        };
    }
}
