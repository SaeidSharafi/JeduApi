<?php

declare(strict_types=1);

use App\Enums\Sms\SmsGatewayEnum;
use App\Services\Sms\NavaphoneSmsService;
use App\Services\Sms\SmsManager;

mutates(SmsManager::class);

beforeEach(function (): void {
    config([
        'sms.gateways.ippanel.enabled'   => false,
        'sms.gateways.navaphone.enabled' => true,
        'sms.active'                     => SmsGatewayEnum::IPPANEL->value,
    ]);
});

it('uses the single enabled gateway even when the configured fallback names another one', function (): void {
    $manager = app(SmsManager::class);

    expect($manager->activeGateway())->toBe(SmsGatewayEnum::NAVAPHONE)
        ->and($manager->provider())->toBeInstanceOf(NavaphoneSmsService::class);
});

it('refuses to pick a gateway when more than one is enabled', function (): void {
    config(['sms.gateways.ippanel.enabled' => true]);

    expect(app(SmsManager::class)->activeGateway())->toBeNull()
        ->and(app(SmsManager::class)->provider())->toBeNull();
});

it('has no active gateway when every gateway is disabled', function (): void {
    config(['sms.gateways.navaphone.enabled' => false]);

    expect(app(SmsManager::class)->activeGateway())->toBeNull();
});
