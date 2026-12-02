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
 * The single gateway whose stored settings resolve to `enabled` is the active
 * one; `config('sms.active')` is only a fallback used to attribute skipped
 * attempts while no gateway is enabled. When the stored settings break the
 * one-gateway invariant the manager refuses to send and logs, instead of
 * picking one or failing over to another provider.
 */
final class SmsManager
{
    public function __construct(
        private readonly IpPanelSmsService $ippanel,
        private readonly NavaphoneSmsService $navaphone,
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

        return $enabled[0];
    }

    public function providerFor(SmsGatewayEnum $gateway): SmsProviderContract
    {
        return match ($gateway) {
            SmsGatewayEnum::IPPANEL   => $this->ippanel,
            SmsGatewayEnum::NAVAPHONE => $this->navaphone,
        };
    }

    public function provider(): ?SmsProviderContract
    {
        $gateway = $this->activeGateway();

        return $gateway === null ? null : $this->providerFor($gateway);
    }

    public function attemptProvider(): SmsProviderContract
    {
        $gateway = $this->activeGateway()
            ?? SmsGatewayEnum::tryFrom((string) config('sms.active'))
            ?? SmsGatewayEnum::IPPANEL;

        return $this->providerFor($gateway);
    }

    public function supports(SmsMechanismEnum $mechanism): bool
    {
        $provider = $this->provider();

        return $provider !== null && in_array($mechanism, $provider->mechanisms(), true);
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
