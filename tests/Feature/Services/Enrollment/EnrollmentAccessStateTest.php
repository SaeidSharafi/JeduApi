<?php

declare(strict_types=1);

use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Exceptions\EnrollmentAccessDeniedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\EnrollmentAccessState;

mutates(EnrollmentAccessState::class);

/**
 * @param  array<string, mixed>  $attributes
 */
function accessStateEnrollment(array $attributes = [], ?int $accessDays = null): Enrollment
{
    $option = ProductDeliveryOption::factory()->create(['access_days' => $accessDays]);

    return Enrollment::factory()->create([
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'access_start_date'          => '2026-01-01',
        'access_end_date'            => '2026-12-31',
        'revocation_status'          => null,
        ...$attributes,
    ]);
}

function enrollmentAccessState(): EnrollmentAccessState
{
    return app(EnrollmentAccessState::class);
}

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
});

it('derives active and effective access for a window that covers now', function (): void {
    $enrollment = accessStateEnrollment();

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeTrue();
});

it('derives expired once the window end has passed', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => '2025-01-01',
        'access_end_date'   => '2025-12-31',
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();
});

it('derives expired for an enrollment without an access window', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => null,
        'access_end_date'   => null,
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();
});

it('never expires an unlimited window that has started', function (): void {
    $enrollment = accessStateEnrollment(['access_end_date' => null]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeTrue();
});

it('keeps a future-start window active but not yet enterable', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => '2026-12-01',
        'access_end_date'   => '2026-12-31',
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();
});

it('re-opens a stored expired enrollment when the window is in the future', function (): void {
    $enrollment = accessStateEnrollment([
        'enrollment_status' => EnrollmentStatusEnum::EXPIRED,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2027-12-31',
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeTrue();
});

it('does not re-open a revoked enrollment from its window', function (): void {
    $enrollment = accessStateEnrollment([
        'enrollment_status' => EnrollmentStatusEnum::EXPIRED,
        'revocation_status' => EnrollmentRevocationStatusEnum::REVOKED,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2027-12-31',
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();
});

it('preserves terminal and post-payment statuses', function (EnrollmentStatusEnum $stored): void {
    $enrollment = accessStateEnrollment(['enrollment_status' => $stored]);

    expect(enrollmentAccessState()->status($enrollment))->toBe($stored)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();
})->with([
    'awaiting payment' => [EnrollmentStatusEnum::AWAITING_PAYMENT],
    'suspended'        => [EnrollmentStatusEnum::SUSPENDED],
    'cancelled'        => [EnrollmentStatusEnum::CANCELLED],
]);

it('refuses entry for an ended window with the existing message key', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => '2025-01-01',
        'access_end_date'   => '2025-12-31',
    ]);

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->toThrow(EnrollmentAccessDeniedException::class, __('messages.enrollments.access_expired'));
});

it('refuses entry before the window starts', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => '2026-12-01',
        'access_end_date'   => '2026-12-31',
    ]);

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->toThrow(EnrollmentAccessDeniedException::class, __('messages.enrollments.access_not_started'));
});

it('refuses entry when the enrollment has no window at all', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => null,
        'access_end_date'   => null,
    ]);

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->toThrow(EnrollmentAccessDeniedException::class, __('messages.enrollments.access_window_missing'));
});

it('reports the stored state as the reason instead of calling every refusal an expiry', function (
    EnrollmentStatusEnum $stored,
    string $messageKey,
): void {
    $enrollment = accessStateEnrollment(['enrollment_status' => $stored]);

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->toThrow(EnrollmentAccessDeniedException::class, __($messageKey));
})->with([
    'suspended'        => [EnrollmentStatusEnum::SUSPENDED, 'messages.enrollments.access_suspended'],
    'cancelled'        => [EnrollmentStatusEnum::CANCELLED, 'messages.enrollments.access_cancelled'],
    'awaiting payment' => [EnrollmentStatusEnum::AWAITING_PAYMENT, 'messages.enrollments.access_payment_pending'],
]);

it('treats an impossible window as expired without breaking the reader', function (): void {
    $enrollment = accessStateEnrollment([
        'access_start_date' => '2026-12-01',
        'access_end_date'   => '2026-01-01',
    ]);

    expect(enrollmentAccessState()->status($enrollment))->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and(enrollmentAccessState()->hasEffectiveAccess($enrollment))->toBeFalse();

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.invalid_access_window'));
});

it('allows entry while the window is effective', function (): void {
    $enrollment = accessStateEnrollment();

    expect(fn (): mixed => enrollmentAccessState()->assertCanEnter($enrollment))
        ->not->toThrow(UnrecoverableProvisioningException::class);
});
