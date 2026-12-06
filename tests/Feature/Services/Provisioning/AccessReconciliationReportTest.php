<?php

declare(strict_types=1);

use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Integrations\MoodleClientContract;
use App\Enums\AccessDriftDirectionEnum;
use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Fakes\FakeLmsEightService;
use App\Services\Provisioning\AccessReconciliationReport;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;

mutates(AccessReconciliationReport::class);

/**
 * An enrollment whose provider grant was recorded successfully.
 */
function reconcileAccessEnrollment(
    ProvisioningProviderEnum $provider,
    EnrollmentStatusEnum $status,
    string $intendedStart,
    ?string $intendedEnd,
    ?CarbonImmutable $grantedStart,
    ?CarbonImmutable $grantedEnd,
    ?EnrollmentRevocationStatusEnum $revocation = null,
    bool $storeWindow = true,
    ?EnrollmentRevocationStatusEnum $providerRevocation = null,
): Enrollment {
    $customer = User::factory()->create();
    $method   = match ($provider) {
        ProvisioningProviderEnum::MOODLE    => DeliveryMethodEnum::LMS_MOODLE,
        ProvisioningProviderEnum::LMS_EIGHT => DeliveryMethodEnum::LMS_EIGHT,
    };

    $enrollment = createEnrollment($customer, $method);
    $reference  = match ($provider) {
        ProvisioningProviderEnum::MOODLE => [
            'moodle_user_id'   => 77,
            'moodle_username'  => 'nc1234567890',
            'moodle_course_id' => 55,
        ],
        ProvisioningProviderEnum::LMS_EIGHT => [
            'lms_username'  => 'reconcile_user',
            'lms_course_id' => 55,
        ],
    };

    $outcome = [
        'status' => 'success',
        'data'   => $reference,
    ];
    if ($storeWindow) {
        $outcome['window'] = [
            'start' => $grantedStart?->toISOString(),
            'end'   => $grantedEnd?->toISOString(),
        ];
    }

    $provisioningData = ['providers' => [$provider->value => $outcome]];
    if ($providerRevocation !== null) {
        $provisioningData['revocation']['providers'][$provider->value] = [
            'status' => $providerRevocation->value,
        ];
    }

    $enrollment->forceFill([
        'enrollment_status' => $status,
        'access_start_date' => $intendedStart,
        'access_end_date'   => $intendedEnd,
        'revocation_status' => $revocation,
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [[
                'provider'   => $provider->value,
                'applicable' => true,
                'readiness'  => 'ready',
            ]],
            'status' => 'healthy',
        ],
        'provisioning_data' => $provisioningData,
    ])->saveQuietly();

    return $enrollment->fresh();
}

function seedLmsEightGrant(): FakeLmsEightService
{
    $fake = new FakeLmsEightService();
    $fake->grantCourseAccess('reconcile_user', '55', new AccessWindow(null, null), 'seed');

    app()->instance(LmsEightClientContract::class, $fake);

    return $fake;
}

it('reads Moodle membership through the new read-only seam', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $this->mock(MoodleClientContract::class, function ($mock): void {
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('isUserEnrolledInCourse')->once()->with(77, 55)->andReturn(true);
    });
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::MOODLE,
        EnrollmentStatusEnum::EXPIRED,
        '2026-01-01',
        '2026-01-10',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run(provider: ProvisioningProviderEnum::MOODLE)->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->provider)->toBe('moodle')
        ->and($entry->enrollmentUuid)->toBe($enrollment->uuid);
});

it('only scans active, suspended and expired enrollments', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    $drifted = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::CANCELLED,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $result = app(AccessReconciliationReport::class)->run();

    expect($result->entries)->toHaveCount(1)
        ->and($result->entries[0]->enrollmentUuid)->toBe($drifted->uuid);
});

it('reports a provider that still allows access after the intended expiry', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::EXPIRED,
        '2026-01-01',
        '2026-01-10',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $result = app(AccessReconciliationReport::class)->run(repair: true);
    $entry  = $result->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->unknown)->toBeFalse()
        ->and($entry->allowsAccess)->toBeTrue()
        ->and($entry->repairable)->toBeFalse()
        ->and($entry->repaired)->toBeFalse()
        ->and($enrollment->provisioningAttempts()->count())->toBe(0)
        ->and($entry->enrollmentUuid)->toBe($enrollment->uuid);
});

it('reports a granted window that ends earlier than the intended window', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER)
        ->and($entry->unknown)->toBeFalse()
        ->and($entry->repairable)->toBeTrue();
});

it('reports a granted window that ends later than intended as the provider allowing more', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-04-15 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->unknown)->toBeFalse()
        ->and($entry->repairable)->toBeFalse();
});

it('reports a granted window that starts earlier than intended as the provider allowing more', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-15',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->unknown)->toBeFalse();
});

it('reports an unlimited mismatch', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        null,
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::UNLIMITED_MISMATCH)
        ->and($entry->granted?->isUnlimited())->toBeTrue()
        ->and($entry->repairable)->toBeTrue();
});

it('does not report a window boundary difference within one day', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01 12:00:00', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBeNull()
        ->and($entry->unknown)->toBeFalse();
});

it('reports an unreachable provider as unknown instead of drift', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listActiveCourses')
            ->andThrow(new RecoverableProvisioningException('provider down'));
    });
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->unknown)->toBeTrue()
        ->and($entry->direction)->toBeNull()
        ->and($entry->reachable)->toBeFalse();
});

it('ignores a teacher role when deciding whether the provider still allows access', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listActiveCourses')
            ->andReturn([[
                'id'    => '55',
                'slug'  => 'course-55',
                'title' => 'Course 55',
                'role'  => 'teacher',
                'url'   => 'https://window.eight.ir/learn/55',
            ]]);
    });
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::EXPIRED,
        '2026-01-01',
        '2026-01-10',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->allowsAccess)->toBeFalse()
        ->and($entry->direction)->toBeNull()
        ->and($entry->unknown)->toBeFalse();
});

it('does not report a missing provider grant as drift when a revocation was recorded', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    app(LmsEightClientContract::class)->revokeCourseAccess('reconcile_user', '55', 'seed');
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01 23:59:59', 'Asia/Tehran'),
        EnrollmentRevocationStatusEnum::REVOKED,
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBeNull()
        ->and($entry->unknown)->toBeFalse();
});

it('treats a correctly revoked suspended enrollment as in sync', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    app(LmsEightClientContract::class)->revokeCourseAccess('reconcile_user', '55', 'seed');
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::SUSPENDED,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01 23:59:59', 'Asia/Tehran'),
        EnrollmentRevocationStatusEnum::REVOKED,
        providerRevocation: EnrollmentRevocationStatusEnum::REVOKED,
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBeNull()
        ->and($entry->unknown)->toBeFalse()
        ->and($entry->allowsAccess)->toBeFalse();
});

it('reports a suspension whose revocation failed while the provider still allows access', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::SUSPENDED,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01 23:59:59', 'Asia/Tehran'),
        EnrollmentRevocationStatusEnum::FAILED,
        providerRevocation: EnrollmentRevocationStatusEnum::FAILED,
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->unknown)->toBeFalse()
        ->and($entry->repairable)->toBeFalse();
});

it('treats a correctly revoked expired enrollment as in sync', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    app(LmsEightClientContract::class)->revokeCourseAccess('reconcile_user', '55', 'seed');
    reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::EXPIRED,
        '2026-01-01',
        '2026-01-10',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
        EnrollmentRevocationStatusEnum::REVOKED,
        providerRevocation: EnrollmentRevocationStatusEnum::REVOKED,
    );

    $entry = app(AccessReconciliationReport::class)->run()->entries[0];

    expect($entry->direction)->toBeNull()
        ->and($entry->unknown)->toBeFalse();
});

it('produces the same report twice without writing anything', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );
    $before = $enrollment->provisioning_data;
    $report = app(AccessReconciliationReport::class);

    $first  = $report->run();
    $second = $report->run();

    expect($second->toArray())->toBe($first->toArray())
        ->and($enrollment->fresh()->provisioning_data)->toBe($before)
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);
});

it('repairs only the inspected provider and leaves its second report clean', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $fake       = seedLmsEightGrant();
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran'),
    );
    $enrollment->customer->updateQuietly(['civil_id' => '1234567890', 'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE]);
    $fake->grantCourseAccess('nc1234567890', '55', new AccessWindow(null, null), 'seed');
    $outcomes                                                   = $enrollment->provisioning_data;
    $outcomes['providers']['lms_eight']['data']['lms_username'] = 'nc1234567890';
    $plan                                                       = $enrollment->provisioning_plan;
    $plan['providers'][]                                        = ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'];
    $enrollment->forceFill(['provisioning_plan' => $plan, 'provisioning_data' => $outcomes])->saveQuietly();
    $report = app(AccessReconciliationReport::class);

    $repaired = $report->run(provider: ProvisioningProviderEnum::LMS_EIGHT, repair: true);

    expect($repaired->entries[0]->repaired)->toBeTrue()
        ->and($enrollment->provisioningAttempts()->count())->toBe(1);

    $attempt = $enrollment->provisioningAttempts()->sole();
    expect($attempt->provider)->toBe(ProvisioningProviderEnum::LMS_EIGHT)
        ->and(data_get($attempt->failure_metadata, 'repair_only'))->toBeTrue()
        ->and(data_get($attempt->failure_metadata, 'kind'))->toBe('access_reconciliation')
        ->and(data_get($attempt->failure_metadata, 'requested_status'))->toBe(EnrollmentStatusEnum::ACTIVE->value)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.window.end'))
        ->toBe(CarbonImmutable::parse('2026-03-01', 'Asia/Tehran')->endOfDay()->toISOString());

    $second = $report->run();

    expect($second->entries[0]->direction)->toBeNull()
        ->and($second->entries[0]->unknown)->toBeFalse()
        ->and($enrollment->provisioningAttempts()->count())->toBe(1);
});

it('filters by provider before applying the enrollment limit', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    $start = CarbonImmutable::parse('2026-01-01', 'Asia/Tehran');
    reconcileAccessEnrollment(ProvisioningProviderEnum::MOODLE, EnrollmentStatusEnum::ACTIVE, '2026-01-01', '2026-03-01', $start, null);
    $eight = reconcileAccessEnrollment(ProvisioningProviderEnum::LMS_EIGHT, EnrollmentStatusEnum::ACTIVE, '2026-01-01', '2026-03-01', $start, null);

    $result = app(AccessReconciliationReport::class)->run(provider: ProvisioningProviderEnum::LMS_EIGHT, limit: 1);

    expect($result->truncated)->toBeFalse()
        ->and($result->entries)->toHaveCount(1)
        ->and($result->entries[0]->enrollmentUuid)->toBe($eight->uuid);
});

it('reports missing live membership without repairing it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $fake = seedLmsEightGrant();
    $fake->revokeCourseAccess('reconcile_user', '55', 'seed');
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-03-01', 'Asia/Tehran')->endOfDay(),
    );

    $entry = app(AccessReconciliationReport::class)->run(repair: true)->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER)
        ->and($entry->note)->toBe('provider_membership_missing')
        ->and($entry->repairable)->toBeFalse()
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);
});

it('reports a grant still present after revocation even though the dates cover today', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    seedLmsEightGrant();
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10', 'Asia/Tehran')->endOfDay(),
        providerRevocation: EnrollmentRevocationStatusEnum::REVOKED,
    );

    $entry = app(AccessReconciliationReport::class)->run(repair: true)->entries[0];

    expect($entry->direction)->toBe(AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY)
        ->and($entry->note)->toBe('provider_access_present_despite_revocation')
        ->and($entry->repairable)->toBeFalse()
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);
});

it('skips repair if the enrollment was suspended during provider inspection', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $enrollment = reconcileAccessEnrollment(
        ProvisioningProviderEnum::LMS_EIGHT,
        EnrollmentStatusEnum::ACTIVE,
        '2026-01-01',
        '2026-03-01',
        CarbonImmutable::parse('2026-01-01', 'Asia/Tehran'),
        CarbonImmutable::parse('2026-01-10', 'Asia/Tehran')->endOfDay(),
    );
    $this->mock(LmsEightClientContract::class, function ($mock) use ($enrollment): void {
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listActiveCourses')->once()->andReturnUsing(function () use ($enrollment): array {
            $enrollment->updateQuietly(['enrollment_status' => EnrollmentStatusEnum::SUSPENDED]);

            return [['id' => '55', 'role' => 'student']];
        });
    });

    $entry = app(AccessReconciliationReport::class)->run(repair: true)->entries[0];

    expect($entry->repaired)->toBeFalse()
        ->and($entry->note)->toBe('repair_skipped_stale_or_busy')
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);
});
