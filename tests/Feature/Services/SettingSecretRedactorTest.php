<?php

declare(strict_types=1);

use App\Enums\System\SettingKeyEnum;
use App\Models\AdminActionLog;
use App\Models\Setting;
use App\Models\Staff;
use App\Services\SettingSecretRedactor;
use App\Services\SettingsService;

mutates(SettingSecretRedactor::class);

/**
 * Every registered secret path with a representative plaintext value.
 *
 * @return array<string, array{0: SettingKeyEnum, 1: string, 2: string}>
 */
function declaredIntegrationSecrets(): array
{
    $datasets = [];

    foreach (SettingKeyEnum::cases() as $key) {
        if (! $key->hasSecrets()) {
            continue;
        }

        foreach ($key->readableSecretFields() as $field) {
            $datasets["{$key->value}.{$field}"] = [$key, $field, "plain-{$key->value}-{$field}"];
        }
    }

    return $datasets;
}

it('redacts every field an integration setting declares as a secret', function (SettingKeyEnum $key, string $field, string $plaintext): void {
    $value = ['enabled' => true, 'base_url' => 'https://example.com'];
    data_set($value, $field, $plaintext);
    $redacted = app(SettingSecretRedactor::class)->redact($key->value, $value);

    expect(data_get($redacted, $field))->toBe(SettingSecretRedactor::REDACTED, "{$key->value}.{$field} was not redacted")
        ->and($redacted['base_url'])->toBe('https://example.com');
})->with(fn (): array => declaredIntegrationSecrets());

it('redacts every declared secret of a stored setting through the read path', function (SettingKeyEnum $key, string $field, string $plaintext): void {
    $value = ['enabled' => true];
    data_set($value, $field, $plaintext);
    Setting::factory()->create(['key' => $key->value, 'value' => $value]);

    $stored   = app(SettingsService::class)->get($key);
    $redacted = app(SettingSecretRedactor::class)->redact($key->value, $stored);

    expect(data_get($redacted, $field))->toBe(SettingSecretRedactor::REDACTED);
})->with(fn (): array => declaredIntegrationSecrets());

it('audit logs a skyroom write with its secrets redacted', function (): void {
    $staff = Staff::factory()->create();

    $this->actingAs($staff, 'staff');

    app(SettingsService::class)->set(SettingKeyEnum::SKYROOM, [
        'enabled'  => true,
        'base_url' => 'https://www.skyroom.online/skyroom/api',
        'api_key'  => 'skyroom-real-key',
        'secret'   => 'skyroom-real-secret',
    ]);

    $log = AdminActionLog::where('route_name', 'settings.integration.skyroom')->firstOrFail();

    expect($log->request_data['value']['api_key'])->toBe(SettingSecretRedactor::REDACTED)
        ->and($log->request_data['value']['secret'])->toBe(SettingSecretRedactor::REDACTED)
        ->and($log->request_data['value']['base_url'])->toBe('https://www.skyroom.online/skyroom/api');
});

it('a setting with no declared secret fields passes through unchanged', function (): void {
    $value = app(SettingSecretRedactor::class)->redact('contact_info', [
        'support_email' => 'test@example.com',
        'phone'         => '02100000000',
    ]);

    expect($value)->toBe([
        'support_email' => 'test@example.com',
        'phone'         => '02100000000',
    ]);
});

it('redacts a declared secret field even when its stored value is null', function (): void {
    $value = app(SettingSecretRedactor::class)->redact('skyroom', [
        'enabled' => true,
        'api_key' => null,
    ]);

    expect($value['api_key'])->toBe(SettingSecretRedactor::REDACTED);
});

it('passes a non-array setting value through untouched', function (): void {
    expect(app(SettingSecretRedactor::class)->redact('skyroom', 'plain-string'))->toBe('plain-string')
        ->and(app(SettingSecretRedactor::class)->redact('skyroom', null))->toBeNull();
});

it('reports which setting keys declare secrets', function (): void {
    $redactor = app(SettingSecretRedactor::class);

    expect($redactor->hasSecrets('skyroom'))->toBeTrue()
        ->and($redactor->hasSecrets('niliroom'))->toBeTrue()
        ->and($redactor->hasSecrets('sms.ippanel'))->toBeTrue()
        ->and($redactor->hasSecrets('contact_info'))->toBeFalse();
});
