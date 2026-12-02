<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Provisioning\ProvisioningProvider;
use App\Enums\ProvisioningProviderEnum;
use App\Services\Provisioning\Providers\ImsProvisioningProvider;
use App\Services\Provisioning\Providers\LmsEightProvisioningProvider;
use App\Services\Provisioning\Providers\MoodleProvisioningProvider;
use App\Services\Provisioning\Providers\MoodleQuizProvisioningProvider;
use App\Services\Provisioning\Providers\SkyroomProvisioningProvider;
use App\Services\Provisioning\Providers\SpotPlayerProvisioningProvider;
use InvalidArgumentException;

final readonly class ProvisioningProviderRegistry
{
    public function __construct(
        private MoodleProvisioningProvider $moodle,
        private ImsProvisioningProvider $ims,
        private LmsEightProvisioningProvider $lmsEight,
        private SpotPlayerProvisioningProvider $spotPlayer,
        private MoodleQuizProvisioningProvider $moodleQuiz,
        private SkyroomProvisioningProvider $skyroom,
    ) {}

    public function resolve(ProvisioningProviderEnum $provider): ProvisioningProvider
    {
        return match ($provider) {
            ProvisioningProviderEnum::MOODLE      => $this->moodle,
            ProvisioningProviderEnum::IMS         => $this->ims,
            ProvisioningProviderEnum::LMS_EIGHT   => $this->lmsEight,
            ProvisioningProviderEnum::SPOTPLAYER  => $this->spotPlayer,
            ProvisioningProviderEnum::MOODLE_QUIZ => $this->moodleQuiz,
            ProvisioningProviderEnum::SKYROOM     => $this->skyroom,
            default                               => throw new InvalidArgumentException("Provider [{$provider->value}] has no adapter yet."),
        };
    }
}
