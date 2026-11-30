<?php

declare(strict_types=1);

namespace App\Actions\Admin\Settings;

use App\Data\Admin\Settings\Gateway\GatewaySettingCreateData;
use App\Enums\System\SettingKeyEnum;
use App\Services\SettingSecretRedactor;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;

/**
 * Persists ACECR REST settings.
 *
 * Only ACECR-specific rules live here: an omitted `config` keeps the stored
 * gateway override, and enabling the gateway requires every signing credential
 * to be available from the request, the stored row, or the deployment default.
 * Credential preservation itself belongs to {@see SettingsService::set()}.
 */
final readonly class UpdateAcecrGatewaySettingsAction
{
    public function __construct(private SettingsService $settings) {}

    public function handle(GatewaySettingCreateData $data): void
    {
        $key   = SettingKeyEnum::ACECR;
        $saved = $this->settings->get($key);
        $value = $data->toArray();

        if (! isset($value['config'])) {
            $value['config'] = ['gateway' => data_get($saved, 'config.gateway')];
        }

        if ($data->enabled) {
            $this->assertCredentialsAvailable($key, $value, $saved);
        }

        $this->settings->set($key, $value);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function assertCredentialsAvailable(SettingKeyEnum $key, array $value, mixed $saved): void
    {
        $errors = [];

        foreach ($key->secretFields() as $path) {
            $effective = data_get($value, $path);

            if ($effective === null || $effective === SettingSecretRedactor::REDACTED) {
                $effective = data_get($saved, $path);
            }

            $fallback = config('payments.acecr_rest.'.str($path)->after('config.')->toString());

            if (blank($effective) && blank($fallback)) {
                $errors[$path] = __('validation.required', [
                    'attribute' => __('validation.attributes.payment_gateway.'.str($path)->after('config.')->toString()),
                ]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
