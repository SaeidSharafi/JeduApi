<?php

declare(strict_types=1);

use App\Actions\Admin\Settings\Provisioning\BuildProvisioningProviderSettingAction;
use App\Data\Admin\Settings\Provisioning\LmsEightProviderSettingData;
use App\Data\Admin\Settings\Provisioning\MoodleProviderSettingData;
use App\Enums\Provisioning\ProvisioningProviderSettingsEnum;
use App\Http\Controllers\Api\Admin\SsoProvidersController;
use App\Models\Setting;
use App\Services\SettingsService;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(
    SsoProvidersController::class,
    BuildProvisioningProviderSettingAction::class,
    ProvisioningProviderSettingsEnum::class,
    MoodleProviderSettingData::class,
    LmsEightProviderSettingData::class,
);

/**
 * Store one provider configuration and drop the settings cache so both the
 * endpoint and the adapter resolve the new row.
 *
 * @param  array<string, mixed>  $value
 */
function storeSsoProviderSetting(string $key, array $value): void
{
    Setting::updateOrCreate(
        ['key' => $key],
        ['value' => $value, 'type' => 'json', 'group' => 'integrations'],
    );

    app(SettingsService::class)->forget();
}

describe('Admin / SSO providers', function (): void {
    it('returns 401 for unauthenticated request', function (): void {
        $this->getJson(route('api.v1.admin.sso.providers'))
            ->assertUnauthorized();
    });

    it('reports both SSO providers as unavailable by default', function (): void {
        $this->admin_user();

        $response = $this->getJson(route('api.v1.admin.sso.providers'));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.key', ProvisioningProviderSettingsEnum::MOODLE->value)
            ->assertJsonPath('data.0.state', ['enabled' => false, 'configured' => false, 'ready' => false])
            ->assertJsonPath('data.1.key', ProvisioningProviderSettingsEnum::LMS_EIGHT->value)
            ->assertJsonPath('data.1.state', ['enabled' => false, 'configured' => false, 'ready' => false]);

        expect(array_column($response->json('data'), 'key'))->toBe([
            ProvisioningProviderSettingsEnum::MOODLE->value,
            ProvisioningProviderSettingsEnum::LMS_EIGHT->value,
        ]);
    });

    it('reports enabled and configured providers as ready', function (): void {
        $this->admin_user();

        storeSsoProviderSetting('moodle', [
            'enabled'            => true,
            'base_url'           => 'https://moodle.test',
            'token'              => 'moodle-service-token',
            'auth_userkey_token' => 'moodle-login-token',
        ]);
        storeSsoProviderSetting('lms_eight', [
            'enabled'  => true,
            'base_url' => 'https://apiwindow.eight.ir/api/shop/v1',
            'api_key'  => 'lms-eight-key',
            'origin'   => 'https://api.eight.ir',
        ]);

        $this->getJson(route('api.v1.admin.sso.providers'))
            ->assertOk()
            ->assertJsonPath('data.0.state', ['enabled' => true, 'configured' => true, 'ready' => true])
            ->assertJsonPath('data.1.state', ['enabled' => true, 'configured' => true, 'ready' => true]);
    });

    it('reports a disabled provider with complete credentials as not ready', function (): void {
        $this->admin_user();

        storeSsoProviderSetting('lms_eight', [
            'enabled'  => false,
            'base_url' => 'https://apiwindow.eight.ir/api/shop/v1',
            'api_key'  => 'lms-eight-key',
            'origin'   => 'https://api.eight.ir',
        ]);

        $this->getJson(route('api.v1.admin.sso.providers'))
            ->assertOk()
            ->assertJsonPath('data.1.state', ['enabled' => false, 'configured' => true, 'ready' => false]);
    });

    it('reports an enabled provider with a cleared secret as not ready', function (): void {
        $this->admin_user();

        storeSsoProviderSetting('moodle', [
            'enabled'            => true,
            'base_url'           => 'https://moodle.test',
            'token'              => '',
            'auth_userkey_token' => 'moodle-login-token',
        ]);

        $this->getJson(route('api.v1.admin.sso.providers'))
            ->assertOk()
            ->assertJsonPath('data.0.state', ['enabled' => true, 'configured' => false, 'ready' => false]);
    });

    it('is readable by a staff member without any permission', function (): void {
        $this->authorized_user([]);

        $this->getJson(route('api.v1.admin.sso.providers'))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    });
});
