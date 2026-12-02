<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\SmsLog;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'sms.gateways.ippanel.enabled'       => true,
        'sms.gateways.ippanel.api_key'       => 'test-key',
        'sms.gateways.ippanel.from'          => '1000',
        'sms.gateways.ippanel.sandbox'       => false,
        'sms.notifications.otp.pattern_code' => 'otp-pattern',
    ]);

    Http::fake(['api2.ippanel.com/*' => Http::response(['data' => ['message_id' => 'm-test']], 200)]);
});

it('sends a test pattern with sample variables and logs it', function (): void {
    $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

    $response = $this->postJson(
        route('api.v1.admin.settings.sms-notifications.test', ['option' => 'otp']),
        ['phone' => '09123456789'],
    );

    $response->assertOk()
        ->assertJsonPath('data.ok', true)
        ->assertJsonPath('data.mechanism', 'pattern')
        ->assertJsonPath('data.provider_message_id', 'm-test');

    Http::assertSent(fn ($request): bool => $request->data()['code'] === 'otp-pattern'
        && $request->data()['variable']                              === ['code' => '123456']);

    expect(SmsLog::query()->where('type', 'TEST')->count())->toBe(1);
});

it('returns the Navatel credential error instead of a 500', function (): void {
    config([
        'sms.gateways.ippanel.enabled'       => false,
        'sms.gateways.navaphone.enabled'     => true,
        'sms.gateways.navaphone.api_key'     => 'bad-key',
        'sms.gateways.navaphone.from'        => '982182802615',
        'sms.notifications.otp.pattern_code' => '507',
    ]);
    Http::fake(['navaphone.com/*' => Http::response('Unauthorized', 401)]);
    $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

    $this->postJson(
        route('api.v1.admin.settings.sms-notifications.test', ['option' => 'otp']),
        ['phone' => '09123456789'],
    )->assertOk()
        ->assertJsonPath('data.ok', false)
        ->assertJsonPath('data.http_status', 401)
        ->assertJsonPath('data.error', __('sms.errors.navatel_unauthorized'));

    expect(SmsLog::query()->where('type', 'TEST')->latest('id')->first()->status)->toBe(401);
});

it('rejects a test when the option has no pattern', function (): void {
    $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);
    config(['sms.notifications.otp.pattern_code' => '']);

    $this->postJson(
        route('api.v1.admin.settings.sms-notifications.test', ['option' => 'otp']),
        ['phone' => '09123456789'],
    )->assertStatus(422)->assertJsonValidationErrors(['pattern_code']);
});

it('requires the settings update permission', function (): void {
    $this->authorized_user([]);

    $this->postJson(
        route('api.v1.admin.settings.sms-notifications.test', ['option' => 'otp']),
        ['phone' => '09123456789'],
    )->assertForbidden();
});
