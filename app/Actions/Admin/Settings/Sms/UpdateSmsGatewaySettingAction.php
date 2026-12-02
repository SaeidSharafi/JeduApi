<?php

declare(strict_types=1);

namespace App\Actions\Admin\Settings\Sms;

use App\Data\Admin\Settings\Sms\SmsGatewaySettingData;
use App\Enums\Sms\SmsGatewayEnum;
use App\Services\SettingSecretRedactor;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateSmsGatewaySettingAction
{
    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly BuildSmsGatewaySettingAction $buildGatewaySetting,
    ) {}

    /**
     * Persist one gateway's settings and return its read payload.
     *
     * A null (or omitted) `api_key` keeps the stored secret, the redacted
     * placeholder keeps it too, a real string overwrites it, and an explicit
     * empty string clears it. Enabling a gateway that would be left without a
     * stored key is rejected on `api_key`; the required sender number is
     * enforced by the request rules.
     *
     * Enabling a gateway also disables every other gateway in the same
     * transaction, so the one-active-gateway invariant cannot be broken from
     * the panel — including when the other gateway is only enabled by its
     * `config/sms.php` default and has no stored row yet.
     *
     * @return array{key: string, label: string, schema: array<string, list<array<string, mixed>>>, settings: array<string, mixed>}
     */
    public function handle(SmsGatewayEnum $gateway, SmsGatewaySettingData $data): array
    {
        $settingKey = $gateway->settingKey();
        $stored     = $this->settingsService->get($settingKey);
        $stored     = is_array($stored) ? $stored : [];

        // A null (or omitted) key and the masked placeholder both mean "keep the
        // stored secret". SettingsService owns that preservation rule; an explicit
        // empty string clears the credential.
        $keepsStoredKey = $data->api_key === null || $data->api_key === SettingSecretRedactor::REDACTED;
        $effectiveKey   = $keepsStoredKey ? ($stored['api_key'] ?? null) : $data->api_key;

        if ($data->enabled && ($effectiveKey === null || $effectiveKey === '')) {
            throw ValidationException::withMessages([
                'api_key' => __('sms.errors.enable_requires_api_key'),
            ]);
        }

        DB::transaction(function () use ($settingKey, $gateway, $data): void {
            $this->settingsService->set($settingKey, [
                'enabled'      => $data->enabled,
                'label'        => $data->label,
                'from'         => $data->from,
                'pattern_from' => $data->pattern_from ?: $data->from,
                'text_from'    => $data->text_from ?: $data->from,
                'api_key'      => $data->api_key,
                'sandbox'      => $data->sandbox,
            ], 'json', 'sms');

            if ($data->enabled) {
                $this->disableOtherGateways($gateway);
            }
        });

        return $this->buildGatewaySetting->handle($gateway);
    }

    /**
     * Switch off every gateway except the one just enabled.
     *
     * The other gateway's stored value is rewritten in full, because
     * `SettingsService::set()` replaces the payload: the existing sender
     * fields and decrypted credential are carried over so switching back does
     * not require re-entering them. A gateway that is already disabled is
     * skipped, and a gateway whose `enabled` came only from configuration
     * (for example IPPanel's default) still gets a stored `false` so it can no
     * longer resolve as enabled.
     */
    private function disableOtherGateways(SmsGatewayEnum $activeGateway): void
    {
        foreach (SmsGatewayEnum::cases() as $gateway) {
            if ($gateway === $activeGateway) {
                continue;
            }

            $settingKey = $gateway->settingKey();
            $stored     = $this->settingsService->get($settingKey);
            $stored     = is_array($stored) ? $stored : [];
            $settings   = $gateway->resolvedSettings($stored);

            if (! (bool) ($settings['enabled'] ?? false)) {
                continue;
            }

            $value = [
                'enabled'      => false,
                'from'         => (string) ($settings['from'] ?? ''),
                'pattern_from' => $settings['pattern_from'] ?? null,
                'text_from'    => $settings['text_from']    ?? null,
                'api_key'      => $settings['api_key']      ?? null,
                'sandbox'      => (bool) ($settings['sandbox'] ?? false),
            ];

            // Keep a saved label verbatim; when none was saved, leave the key
            // out so the read path keeps resolving the config translation key.
            if (array_key_exists('label', $stored)) {
                $value['label'] = $stored['label'];
            }

            $this->settingsService->set($settingKey, $value, 'json', 'sms');
        }
    }
}
