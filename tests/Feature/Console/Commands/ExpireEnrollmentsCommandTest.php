<?php

declare(strict_types=1);

use App\Console\Commands\ExpireEnrollmentsCommand;
use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;

use function Pest\Laravel\artisan;

mutates(ExpireEnrollmentsCommand::class);

/**
 * @param  array<string, mixed>  $attributes
 */
function expiringEnrollment(array $attributes = [], ?int $accessDays = null): Enrollment
{
    $option = ProductDeliveryOption::factory()->create(['access_days' => $accessDays]);

    return Enrollment::factory()->create([
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'access_start_date'          => '2025-01-01',
        'access_end_date'            => '2025-12-31',
        'revocation_status'          => null,
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
});

it('expires an active enrollment whose window has passed', function (): void {
    $enrollment = expiringEnrollment();

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED);
});

it('expires an enrollment whose end is only derived from its access duration', function (): void {
    $enrollment = expiringEnrollment(['access_end_date' => null], accessDays: 30);

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED);
});

it('never expires an unlimited window', function (): void {
    $enrollment = expiringEnrollment(['access_end_date' => null]);

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
});

it('leaves a window that has not passed active', function (): void {
    $enrollment = expiringEnrollment([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-12-31',
    ]);

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
});

it('does not touch non-active statuses', function (EnrollmentStatusEnum $status): void {
    $enrollment = expiringEnrollment(['enrollment_status' => $status]);

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe($status);
})->with([
    'suspended' => [EnrollmentStatusEnum::SUSPENDED],
    'cancelled' => [EnrollmentStatusEnum::CANCELLED],
]);

it('does not touch an enrollment with a revocation in progress', function (): void {
    $enrollment = expiringEnrollment([
        'revocation_status' => EnrollmentRevocationStatusEnum::PENDING,
    ]);

    artisan('enrollments:expire-access')
        ->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
});

it('does not overwrite a date or lifecycle change made while sweeping the same batch', function (array $interveningChange): void {
    $trigger = expiringEnrollment();
    $target  = expiringEnrollment();

    Enrollment::updated(function (Enrollment $enrollment) use ($trigger, $target, $interveningChange): void {
        if ($enrollment->is($trigger)) {
            $target->updateQuietly($interveningChange);
        }
    });

    artisan('enrollments:expire-access')->assertExitCode(0);

    expect($trigger->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and($target->fresh()->enrollment_status)->toBe($interveningChange['enrollment_status'] ?? EnrollmentStatusEnum::ACTIVE);
})->with([
    'extension' => [['access_end_date' => '2026-12-31']],
    'refund'    => [['enrollment_status' => EnrollmentStatusEnum::CANCELLED, 'revocation_status' => EnrollmentRevocationStatusEnum::REVOKED]],
]);

it('is idempotent', function (): void {
    $enrollment = expiringEnrollment();

    artisan('enrollments:expire-access')->assertExitCode(0);
    artisan('enrollments:expire-access')->assertExitCode(0);

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED);
});

it('limits the writes without starving a later expired row', function (): void {
    $stillActive = expiringEnrollment([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-12-31',
    ]);
    $first  = expiringEnrollment();
    $second = expiringEnrollment();

    artisan('enrollments:expire-access --limit=1')
        ->assertExitCode(0);

    expect($stillActive->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and($first->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED)
        ->and($second->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);

    artisan('enrollments:expire-access --limit=1')
        ->assertExitCode(0);

    expect($second->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED);
});
