<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\System\SettingKeyEnum;

/**
 * LMS Eight integration boundary.
 *
 * Until the provider publishes its API, this service only answers whether the
 * integration is enabled and configured. `ProvisioningPlanResolver` reads that
 * readiness, so an unconfigured LMS Eight plan stays `manual_action_required`
 * and no enrollment attempt is dispatched.
 */
final class LmsEightService extends AbstractIntegrationService implements LmsEightClientContract
{
    protected function getSettingKey(): SettingKeyEnum
    {
        return SettingKeyEnum::LMS_EIGHT;
    }

    protected function getConfigFallbackPath(): string
    {
        return 'provisioning.providers.lms_eight';
    }

    protected function validateConfig(): bool
    {
        // Deliberately does NOT throw — just returns false. assertConfigured() throws.
        return ! empty($this->config['base_url'])
            && ! empty($this->config['api_key'])
            && ! empty($this->config['origin']);
    }
}
