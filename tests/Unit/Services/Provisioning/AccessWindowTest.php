<?php

declare(strict_types=1);

use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;

mutates(AccessWindow::class);

it('rejects a window whose end precedes its start', function (): void {
    expect(fn (): AccessWindow => new AccessWindow(
        CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-01 23:59:59', 'Asia/Tehran'),
    ))->toThrow(UnrecoverableProvisioningException::class);
});

it('exposes the window as UTC unix instants for the provider call', function (): void {
    $window = new AccessWindow(
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Tehran'),
    );

    expect($window->startTimestamp())->toBe(1767213000)
        ->and($window->endTimestamp())->toBe(1798748999)
        ->and($window->isUnlimited())->toBeFalse();
});

it('treats a window without an end as unlimited and sends no end instant', function (): void {
    $startOnly = new AccessWindow(CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'), null);
    $openEnded = new AccessWindow(null, null);

    expect($startOnly->isUnlimited())->toBeTrue()
        ->and($startOnly->startTimestamp())->toBe(1767213000)
        ->and($startOnly->endTimestamp())->toBeNull()
        ->and($openEnded->isUnlimited())->toBeTrue()
        ->and($openEnded->startTimestamp())->toBeNull()
        ->and($openEnded->endTimestamp())->toBeNull();
});
