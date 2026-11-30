<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Contracts\Sms\SmsProviderContract;
use App\Enums\Sms\SmsGatewayEnum;
use App\Enums\Sms\SmsMechanismEnum;
use App\Services\IpPanelSmsService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;

/**
 * Resolves the one active SMS provider and exposes its capabilities.
 *
 * Exactly one gateway may be enabled at a time. When the stored settings break
 * that invariant the manager refuses to send and logs, instead of picking one
 * or failing over to another provider.
 */
final class SmsManager
{
    public function __construct(
        private readonly IpPanelSmsService $ippanel,
        private readonly SettingsService $settings,
    ) {}

    public function activeGateway(): ?SmsGatewayEnum
    {
        $enabled = $this->enabledGateways();

        if (count($enabled) > 1) {
            Log::error('More than one SMS gateway is enabled; refusing to send.', [
                'gateways' => array_map(static fn (SmsGatewayEnum $gateway): string => $gateway->value, $enabled),
            ]);

            return null;
        }

        if ($enabled === []) {
            return null;
        }

        $configured = SmsGatewayEnum::tryFrom((string) config('sms.active'));

        return $configured === $enabled[0] ? $enabled[0] : null;
    }

    public function provider(): ?SmsProviderContract
    {
        return $this->activeGateway() === SmsGatewayEnum::IPPANEL ? $this->ippanel : null;
    }

    public function supports(SmsMechanismEnum $mechanism): bool
    {
        return $this->provider() instanceof SmsProviderContract
            && in_array($mechanism, $this->provider()->mechanisms(), true);
    }

    /**
     * @return list<SmsGatewayEnum>
     */
    private function enabledGateways(): array
    {
        $enabled = [];

        foreach (SmsGatewayEnum::cases() as $gateway) {
            $settings = $gateway->resolvedSettings($this->settings->get($gateway->settingKey()));

            if ((bool) ($settings['enabled'] ?? false)) {
                $enabled[] = $gateway;
            }
        }

        return $enabled;
    }
}
