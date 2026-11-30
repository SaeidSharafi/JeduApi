<?php

declare(strict_types=1);

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\System\SettingKeyEnum;
use App\Models\Setting;
use App\Services\SettingSecretRedactor;
use App\Services\SettingsService;

/**
 * Reshape a request payload into the array the controller actually persists:
 * field order follows GatewaySettingCreateData, with `wallet_topup_enabled`
 * defaulted to false because every concrete gateway DTO serializes it.
 *
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function persistedGatewayPayload(array $payload): array
{
    return [
        'enabled'                 => $payload['enabled']                 ?? null,
        'shop_enabled'            => $payload['shop_enabled']            ?? null,
        'wallet_topup_enabled'    => $payload['wallet_topup_enabled']    ?? false,
        'label'                   => $payload['label']                   ?? null,
        'description'             => $payload['description']             ?? null,
        'icon'                    => $payload['icon']                    ?? null,
        'ims_bank_account_number' => $payload['ims_bank_account_number'] ?? null,
        'config'                  => $payload['config']                  ?? null,
    ];
}

beforeEach(function (): void {
    $this->admin_user();
});

it('encrypts and masks ACECR REST credentials and preserves masked or omitted values on update', function (): void {
    $path    = '/api/v1/admin/settings/payment-gateways/acecr_gateway';
    $payload = ['enabled' => true, 'shop_enabled' => true, 'label' => 'ACECR REST'];
    $secrets = ['api_key' => 'private-center-key', 'api_secret' => 'private-signing-key', 'webhook_secret' => 'private-callback-key'];

    $this->putJson($path, [...$payload, 'config' => [...$secrets, 'gateway' => 'mellat']])
        ->assertOk()->assertJsonPath('data.config.api_key', SettingSecretRedactor::REDACTED)
        ->assertJsonMissing(['api_secret' => $secrets['api_secret']]);

    $stored = Setting::query()->where('key', SettingKeyEnum::ACECR->value)->sole()->value;
    foreach ($secrets as $key => $value) {
        expect($stored['config'][$key])->not->toBe($value);
        expect(Illuminate\Support\Facades\Crypt::decryptString($stored['config'][$key]))->toBe($value);
    }

    $this->putJson($path, [...$payload, 'config' => ['api_key' => SettingSecretRedactor::REDACTED, 'gateway' => 'mellat']])->assertOk();
    $this->putJson($path, $payload)->assertOk();
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.config.api_secret', SettingSecretRedactor::REDACTED)
        ->assertJsonPath('data.config.webhook_secret', SettingSecretRedactor::REDACTED);
    $response = $this->getJson('/api/v1/admin/settings/payment-gateways')->assertOk();
    expect($response->getContent())->not->toContain(...array_values($secrets));

    $effective = app(SettingsService::class)->get(SettingKeyEnum::ACECR);
    expect($effective['config'])->toMatchArray($secrets);
});

it('masks Mellat and Digipay nested credentials while runtime reads stay usable', function (): void {
    $this->putJson('/api/v1/admin/settings/payment-gateways/mellat_gateway', [
        'enabled' => true, 'shop_enabled' => true, 'label' => 'Mellat',
        'config'  => ['terminal_id' => '111', 'username' => 'merchant', 'password' => 'mellat-pass', 'payer_id' => '0', 'test_mode' => false],
    ])->assertOk()->assertJsonPath('data.config.password', SettingSecretRedactor::REDACTED);

    $this->putJson('/api/v1/admin/settings/payment-gateways/digipay', [
        'enabled' => true, 'shop_enabled' => true, 'label' => 'Digipay',
        'config'  => ['client_id' => 'client', 'client_secret' => 'digipay-secret', 'username' => 'user', 'password' => 'digipay-pass', 'sandbox_mode' => false],
    ])->assertOk()
        ->assertJsonPath('data.config.client_secret', SettingSecretRedactor::REDACTED)
        ->assertJsonPath('data.config.password', SettingSecretRedactor::REDACTED);

    $response = $this->getJson('/api/v1/admin/settings/payment-gateways')->assertOk();
    expect($response->getContent())->not->toContain('mellat-pass', 'digipay-secret', 'digipay-pass');

    $mellat  = app(SettingsService::class)->get(SettingKeyEnum::MELLAT);
    $digipay = app(SettingsService::class)->get(SettingKeyEnum::DIGIPAY);

    expect($mellat['config']['password'])->toBe('mellat-pass')
        ->and($digipay['config']['client_secret'])->toBe('digipay-secret')
        ->and($digipay['config']['password'])->toBe('digipay-pass');
});

it('masks legacy flat gateway credentials and does not store them back as plaintext', function (): void {
    Setting::factory()->create([
        'key'   => SettingKeyEnum::MELLAT->value,
        'value' => ['enabled' => true, 'password' => 'legacy-flat-pass', 'config' => ['terminal_id' => '111']],
    ]);

    $this->getJson('/api/v1/admin/settings/payment-gateways/mellat_gateway')
        ->assertOk()
        ->assertJsonPath('data.password', SettingSecretRedactor::REDACTED);

    $this->putJson('/api/v1/admin/settings/payment-gateways/mellat_gateway', [
        'enabled' => true, 'shop_enabled' => true, 'label' => 'Mellat',
        'config'  => ['terminal_id' => '222', 'username' => 'merchant', 'password' => SettingSecretRedactor::REDACTED],
    ])->assertOk();

    $stored = Setting::query()->where('key', SettingKeyEnum::MELLAT->value)->sole()->value;

    expect($stored)->not->toHaveKey('password')
        ->and(Illuminate\Support\Facades\Crypt::decryptString($stored['config']['password']))->toBe('legacy-flat-pass');
});

it('masks a credential supplied by the configuration fallback', function (): void {
    config(['payments.mellat.config.password' => 'env-fallback-secret']);

    $response = $this->getJson('/api/v1/admin/settings/payment-gateways/mellat_gateway')->assertOk()
        ->assertJsonPath('data.config.password', SettingSecretRedactor::REDACTED);

    expect($response->getContent())->not->toContain('env-fallback-secret');
});

it('rejects enabling ACECR REST without effective signing credentials', function (): void {
    config([
        'payments.acecr_rest.api_key'        => null,
        'payments.acecr_rest.api_secret'     => null,
        'payments.acecr_rest.webhook_secret' => null,
    ]);

    $this->putJson('/api/v1/admin/settings/payment-gateways/acecr_gateway', [
        'enabled' => true, 'shop_enabled' => true, 'label' => 'ACECR REST',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['config.api_key', 'config.api_secret', 'config.webhook_secret'])
        ->tap(function ($response): void {
            expect($response->json('errors')['config.webhook_secret'][0])
                ->toContain(__('validation.attributes.payment_gateway.webhook_secret'))
                ->not->toContain('config.webhook_secret');
        });
});

it('translates gateway validation attribute names in error messages', function (): void {
    $response = $this->putJson('/api/v1/admin/settings/payment-gateways/mellat_gateway', [
        'enabled' => true, 'shop_enabled' => true, 'label' => 'Mellat',
        'config'  => ['terminal_id' => '111'],
    ])->assertUnprocessable();

    expect($response->json('errors')['config.username'][0])
        ->toContain(__('validation.attributes.payment_gateway.username'))
        ->not->toContain('config.username');
});

describe('index', function (): void {
    it('returns all payment gateways with their corresponding schemas and stored settings', function (): void {
        // Mocking SettingsService response for wallet
        $mockSettings = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Wallet Payment',
            'description'             => 'Pay using wallet',
            'icon'                    => null,
            'ims_bank_account_number' => '112233',
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('get')
            ->with(SettingKeyEnum::WALLET, Mockery::any())
            ->andReturn($mockSettings)
            ->shouldReceive('get')
            ->andReturn([]); // return empty for other gateways

        $response = $this->getJson('/api/v1/admin/settings/payment-gateways');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'key',
                        'label',
                        'schema' => [
                            'general',
                        ],
                        'settings',
                    ],
                ],
            ]);

        // Assert that WALLET schema is simple, and MELLAT has config keys prefixed
        $data = $response->json('data');

        $wallet = collect($data)->firstWhere('key', PaymentMethodEnum::WALLET->value);
        expect($wallet['schema'])->not->toHaveKey('config')
            ->and($wallet['settings']['label'])->toBe('Wallet Payment');

        $mellat = collect($data)->firstWhere('key', PaymentMethodEnum::MELLAT_GATEWAY->value);

        expect($mellat['schema'])->toHaveKey('credentials');
        expect($mellat['schema'])->toHaveKey('testing');

        // Ensure config keys in Mellat's schema are prefixed with 'config.'
        $terminalIdField = collect($mellat['schema']['credentials'])->firstWhere('key', 'config.terminal_id');
        expect($terminalIdField)->not->toBeNull();

        $payerIdField = collect($mellat['schema']['credentials'])->firstWhere('key', 'config.payer_id');
        expect($payerIdField)->not->toBeNull();
    });

    it('lists the ACECR integrations separately without exposing REST credentials', function (): void {
        config([
            'payments.acecr_rest.api_key'        => 'private-api-key',
            'payments.acecr_rest.api_secret'     => 'private-api-secret',
            'payments.acecr_rest.webhook_secret' => 'private-webhook-secret',
        ]);

        $response = $this->getJson('/api/v1/admin/settings/payment-gateways')->assertOk();
        $gateways = collect($response->json('data'))->keyBy('key');
        $legacy   = $gateways->get(PaymentMethodEnum::ACECR_LEGACY_GATEWAY->value);
        $rest     = $gateways->get(PaymentMethodEnum::ACECR_GATEWAY->value);

        expect(collect($legacy['schema']['credentials'])->pluck('key')->all())->toBe(['config.terminal_id', 'config.additional_data'])
            ->and(collect($rest['schema']['credentials'])->pluck('key')->all())->toBe(['config.api_key', 'config.api_secret', 'config.webhook_secret', 'config.gateway'])
            ->and($legacy['settings']['enabled'])->toBeFalse()
            ->and($rest['settings']['enabled'])->toBeFalse()
            ->and($response->getContent())->not->toContain('private-api-key', 'private-api-secret', 'private-webhook-secret');
    });

    it('exposes wallet_topup_enabled as a boolean general field for every gateway', function (): void {
        $this->mock(SettingsService::class)
            ->shouldReceive('get')
            ->andReturn([]);

        $response = $this->getJson('/api/v1/admin/settings/payment-gateways');

        $response->assertOk();

        foreach ($response->json('data') as $gateway) {
            $field = collect($gateway['schema']['general'])->firstWhere('key', 'wallet_topup_enabled');

            expect($field)->not->toBeNull()
                ->and($field['type'])->toBe('boolean');
        }
    });

    it('converts icon from array to MediaData when icon is an array', function (): void {
        $iconArray = [
            'id'        => 4,
            'url'       => 'http://jedu.test/storage/fake-media/icon.svg',
            'size'      => 930,
            'file_name' => 'icon',
            'alt'       => '',
            'mime_type' => 'image/svg+xml',
            'extension' => 'svg',
            'tag'       => null,
            'thumbnail' => null,
        ];

        $mockSettings = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Bank Transfer',
            'description'             => 'Pay via bank',
            'icon'                    => $iconArray,
            'ims_bank_account_number' => '998877',
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('get')
            ->with(SettingKeyEnum::BANK_TRANSFER, Mockery::any())
            ->andReturn($mockSettings)
            ->shouldReceive('get')
            ->andReturn([]);

        $response = $this->getJson('/api/v1/admin/settings/payment-gateways');

        $response->assertOk();

        $data         = $response->json('data');
        $bankTransfer = collect($data)->firstWhere('key', PaymentMethodEnum::BANK_TRANSFER->value);

        expect($bankTransfer['settings']['icon'])->toHaveKeys(['id', 'url', 'size', 'file_name', 'alt', 'mime_type', 'extension', 'tag', 'thumbnail']);
        expect($bankTransfer['settings']['icon']['id'])->toBe(4);
    });
});

describe('show', function (): void {
    it('returns the settings for a specific gateway', function (): void {
        $mockSettings = [
            'enabled'      => true,
            'shop_enabled' => true,
            'label'        => 'Mellat Bank Gateway',
            'config'       => [
                'terminal_id' => '123456',
                'username'    => 'user123',
            ],
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('get')
            ->with(SettingKeyEnum::MELLAT, Mockery::any())
            ->once()
            ->andReturn($mockSettings);

        $response = $this->getJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::MELLAT_GATEWAY->value);

        $response->assertOk()
            ->assertJsonPath('data.label', 'Mellat Bank Gateway')
            ->assertJsonPath('data.config.terminal_id', '123456');
    });
});

describe('update validation', function (): void {
    it('fails when common required fields are missing', function (): void {
        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::WALLET->value, []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['enabled', 'shop_enabled', 'label']);
    });

    it('fails when a complex gateway is missing its nested configuration', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Mellat Gateway',
            'description'             => 'Pay via Mellat',
            'icon'                    => null,
            'ims_bank_account_number' => '9876543210',
            // 'config' is missing entirely
        ];

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::MELLAT_GATEWAY->value, $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['config']);
    });

    it('fails when nested config fields are missing for a complex gateway', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Mellat Gateway',
            'description'             => 'Pay via Mellat',
            'icon'                    => null,
            'ims_bank_account_number' => '9876543210',
            'config'                  => [
                'terminal_id' => '12345678',
                // 'username' and 'password' are required and missing
            ],
        ];

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::MELLAT_GATEWAY->value, $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['config.username']);
    });

    it('fails when a simple gateway tries to submit a config payload', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Wallet Payment',
            'description'             => 'Pay via wallet',
            'icon'                    => null,
            'ims_bank_account_number' => '11223344',
            'config'                  => [
                'some_arbitrary_key' => 'not_allowed',
            ],
        ];

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::WALLET->value, $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['config']);
    });
});

describe('update success', function (): void {
    it('successfully updates a simple gateway config', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Wallet Payment',
            'description'             => 'Pay via wallet',
            'icon'                    => 5,
            'ims_bank_account_number' => '11223344',
            'config'                  => null,
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('set')
            ->with(SettingKeyEnum::WALLET, persistedGatewayPayload($payload))
            ->once()
            ->shouldReceive('get')
            ->with(SettingKeyEnum::WALLET, Mockery::any())
            ->once()
            ->andReturn(persistedGatewayPayload($payload));

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::WALLET->value, $payload);

        $response->assertOk()
            ->assertJsonPath('data.label', 'Wallet Payment')
            ->assertJsonPath('data.config', null);
    });

    it('successfully updates a complex gateway config', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Mellat Bank Gateway',
            'description'             => 'Pay with card',
            'icon'                    => 12,
            'ims_bank_account_number' => '1234567890',
            'config'                  => [
                'terminal_id' => '999888',
                'username'    => 'mellat_user',
                'password'    => 'supersecret',
                'payer_id'    => '7001',
                'test_mode'   => true,
            ],
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('set')
            ->with(SettingKeyEnum::MELLAT, persistedGatewayPayload($payload))
            ->once()
            ->shouldReceive('get')
            ->with(SettingKeyEnum::MELLAT, Mockery::any())
            ->once()
            ->andReturn(persistedGatewayPayload($payload));

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::MELLAT_GATEWAY->value, $payload);

        $response->assertOk()
            ->assertJsonPath('data.label', 'Mellat Bank Gateway')
            ->assertJsonPath('data.config.terminal_id', '999888')
            ->assertJsonPath('data.config.payer_id', '7001')
            ->assertJsonPath('data.config.test_mode', true);
    });

    it('persists wallet_topup_enabled for a simple gateway', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'wallet_topup_enabled'    => true,
            'label'                   => 'Wallet Payment',
            'description'             => 'Pay via wallet',
            'icon'                    => null,
            'ims_bank_account_number' => '11223344',
            'config'                  => null,
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('set')
            ->with(SettingKeyEnum::WALLET, persistedGatewayPayload($payload))
            ->once()
            ->shouldReceive('get')
            ->with(SettingKeyEnum::WALLET, Mockery::any())
            ->once()
            ->andReturn(persistedGatewayPayload($payload));

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::WALLET->value, $payload);

        $response->assertOk()
            ->assertJsonPath('data.wallet_topup_enabled', true);
    });

    it('defaults wallet_topup_enabled to false when omitted', function (): void {
        $payload = [
            'enabled'                 => true,
            'shop_enabled'            => true,
            'label'                   => 'Wallet Payment',
            'description'             => 'Pay via wallet',
            'icon'                    => null,
            'ims_bank_account_number' => '11223344',
            'config'                  => null,
        ];

        $this->mock(SettingsService::class)
            ->shouldReceive('set')
            ->with(SettingKeyEnum::WALLET, persistedGatewayPayload($payload))
            ->once()
            ->shouldReceive('get')
            ->with(SettingKeyEnum::WALLET, Mockery::any())
            ->once()
            ->andReturn(persistedGatewayPayload($payload));

        $response = $this->putJson('/api/v1/admin/settings/payment-gateways/'.PaymentMethodEnum::WALLET->value, $payload);

        $response->assertOk()
            ->assertJsonPath('data.wallet_topup_enabled', false);
    });
});
