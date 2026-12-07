<?php

declare(strict_types=1);

namespace App\Services\Payment\Digipay;

use App\Enums\System\SettingKeyEnum;
use App\Exceptions\Gateway\PaymentGatewayConfigurationException;
use App\Services\SettingsService;

final class DigipayConfigRepository
{
    private mixed $settings;

    public function __construct(SettingsService $settingsService)
    {
        $this->settings = $settingsService->get(SettingKeyEnum::DIGIPAY, config('payments.digipay'));
    }

    public function getClientId(): string
    {
        return $this->required('client_id');
    }

    public function getClientSecret(): string
    {
        return $this->required('client_secret');
    }

    public function getUsername(): string
    {
        return $this->required('username');
    }

    public function getPassword(): string
    {
        return $this->required('password');
    }

    public function isSandbox(): bool
    {
        return (bool) $this->value('sandbox_mode');
    }

    public function getBaseUrl(): string
    {
        $env = $this->isSandbox() ? 'sandbox' : 'production';

        return config("payments.digipay.endpoints.{$env}.base_url");
    }

    public function getTimeout(): int
    {
        return (int) config('payments.digipay.timeout', 30);
    }

    /**
     * Stored credential, preferring the nested admin shape over the flat shape
     * written by older rows, then the deployment default.
     */
    private function value(string $key): mixed
    {
        $nested = data_get($this->settings, 'config');

        if (is_array($nested) && array_key_exists($key, $nested)) {
            return $nested[$key];
        }

        if (is_array($this->settings) && array_key_exists($key, $this->settings)) {
            return $this->settings[$key];
        }

        return config('payments.digipay.config.'.$key);
    }

    private function required(string $key): string
    {
        $value = $this->value($key);

        if (empty($value)) {
            throw new PaymentGatewayConfigurationException(__('payment_gateways.digipay.errors.config_missing', ['key' => $key]));
        }

        return (string) $value;
    }
}
