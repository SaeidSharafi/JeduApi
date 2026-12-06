<?php

declare(strict_types=1);

use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\AccessWindow;

mutates(AccessWindowResolver::class);

function resolverEnrollment(?string $start, ?string $end, ?int $accessDays): Enrollment
{
    $option = ProductDeliveryOption::factory()->create(['access_days' => $accessDays]);

    return Enrollment::factory()->create([
        'product_delivery_option_id' => $option->id,
        'access_start_date'          => $start,
        'access_end_date'            => $end,
    ]);
}

it('uses the staff-set access end instead of the delivery duration', function (): void {
    $window = app(AccessWindowResolver::class)->for(resolverEnrollment('2026-01-01', '2026-06-30', 30));

    expect($window->start?->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00')
        ->and($window->start?->getTimezone()->getName())->toBe('Asia/Tehran')
        ->and($window->end?->format('Y-m-d H:i:s'))->toBe('2026-06-30 23:59:59')
        ->and($window->end?->getTimezone()->getName())->toBe('Asia/Tehran')
        ->and($window->isUnlimited())->toBeFalse();
});

it('derives the access end from the delivery duration when staff set none', function (): void {
    $window = app(AccessWindowResolver::class)->for(resolverEnrollment('2026-01-01', null, 30));

    expect($window->start?->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00')
        ->and($window->end?->format('Y-m-d H:i:s'))->toBe('2026-01-31 23:59:59')
        ->and($window->isUnlimited())->toBeFalse();
});

it('treats an enrollment without an access window as unlimited', function (): void {
    $window = app(AccessWindowResolver::class)->for(resolverEnrollment(null, null, null));

    expect($window->start)->toBeNull()
        ->and($window->end)->toBeNull()
        ->and($window->isUnlimited())->toBeTrue();
});

it('rejects a staff-set end that precedes the access start', function (): void {
    $enrollment = resolverEnrollment('2026-06-01', '2026-01-01', null);

    expect(fn (): AccessWindow => app(AccessWindowResolver::class)->for($enrollment))
        ->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.invalid_access_window'));
});
