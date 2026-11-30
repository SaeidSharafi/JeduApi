<?php

declare(strict_types=1);

namespace App\Actions\Admin\Settings;

use App\Data\Admin\MediaData;
use App\Data\Admin\Settings\Gateway\GatewaySettingCreateData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Services\SettingSecretRedactor;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Builds the admin-facing shape of payment gateway settings.
 *
 * This is the only place a gateway setting is returned to the admin panel, so
 * registered credentials are always masked here — including values supplied by
 * the configuration fallback rather than a stored row.
 */
final readonly class BuildPaymentGatewaySettingAction
{
    public function __construct(
        private SettingsService $settingsService,
        private SettingSecretRedactor $redactor,
    ) {}

    public function settings(PaymentMethodEnum $gateway): mixed
    {
        $settingKey = $gateway->settingKey()
            ?? throw new LogicException("{$gateway->value} is not a configurable payment gateway.");

        $settings = $this->settingsService->get($settingKey, config($settingKey->value));

        if (is_array($settings) && isset($settings['icon']) && is_array($settings['icon'])) {
            $settings['icon'] = MediaData::from($settings['icon']);
        }

        return $this->redactor->redact($settingKey->value, $settings);
    }

    /**
     * @return array{key: string, label: string, schema: array<string, list<array<string, mixed>>>, settings: mixed}
     */
    public function item(PaymentMethodEnum $gateway): array
    {
        return [
            'key'      => $gateway->value,
            'label'    => $gateway->translate(),
            'schema'   => GatewaySettingCreateData::schemaForGateway($gateway),
            'settings' => $this->settings($gateway),
        ];
    }

    /**
     * @return Collection<int, array{key: string, label: string, schema: array<string, list<array<string, mixed>>>, settings: mixed}>
     */
    public function all(): Collection
    {
        return collect(PaymentMethodEnum::cases())
            ->filter(fn (PaymentMethodEnum $gateway): bool => $gateway->settingKey() !== null)
            ->map(fn (PaymentMethodEnum $gateway): array => $this->item($gateway))
            ->values();
    }
}
