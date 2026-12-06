<?php

declare(strict_types=1);

use App\Actions\Admin\Enrollment\UpdateEnrollmentAction;
use App\Data\Admin\Enrollment\EnrollmentUpdateData;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

describe('UpdateEnrollmentAction', function (): void {
    beforeEach(function (): void {
        $this->action = app(UpdateEnrollmentAction::class);
    });

    it('updates enrollment with all fields', function (): void {
        $enrollment = Enrollment::factory()->create([
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Old notes',
        ]);

        $data = EnrollmentUpdateData::from([
            'access_start_date' => '1404-10-11',
            'access_end_date'   => '1405-10-10',
            'notes'             => 'New notes',
        ]);

        $result = $this->action->handle($enrollment, $data);

        expect($result->access_start_date->format('Y-m-d'))->toBe('2026-01-01')
            ->and($result->access_end_date->format('Y-m-d'))->toBe('2026-12-31')
            ->and($result->notes)->toBe('New notes');

        $this->assertDatabaseHas('enrollments', [
            'id'                => $enrollment->id,
            'access_start_date' => '2026-01-01',
            'access_end_date'   => '2026-12-31',
            'notes'             => 'New notes',
        ]);
    });

    it('updates enrollment with nullable fields', function (): void {
        $enrollment = Enrollment::factory()->create([
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Some notes',
        ]);

        $data = EnrollmentUpdateData::from([
            'access_start_date' => null,
            'access_end_date'   => null,
            'notes'             => null,
        ]);

        $result = $this->action->handle($enrollment, $data);

        expect($result->access_start_date)->toBeNull()
            ->and($result->access_end_date)->toBeNull()
            ->and($result->notes)->toBeNull();

        $this->assertDatabaseHas('enrollments', [
            'id'                => $enrollment->id,
            'access_start_date' => null,
            'access_end_date'   => null,
            'notes'             => null,
        ]);
    });

    it('returns fresh enrollment instance', function (): void {
        $enrollment = Enrollment::factory()->create([
            'notes' => 'Original notes',
        ]);

        $data = EnrollmentUpdateData::from([
            'access_start_date' => null,
            'access_end_date'   => null,
            'notes'             => 'Updated notes',
        ]);

        $result = $this->action->handle($enrollment, $data);

        expect($result)->toBeInstanceOf(Enrollment::class)
            ->and($result->notes)->toBe('Updated notes')
            ->and($result->wasRecentlyCreated)->toBeFalse();
    });

    it('appends the reason to enrollment notes without changing access dates', function (): void {
        $enrollment = Enrollment::factory()->create([
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Existing notes',
        ]);

        $result = $this->action->handle($enrollment, EnrollmentUpdateData::from([
            'access_start_date' => '1403-10-12',
            'access_end_date'   => '1404-10-10',
            'notes'             => 'Existing notes',
            'reason'            => 'Customer requested an extension.',
        ]));

        expect($result->notes)->toContain('Existing notes', 'Customer requested an extension.')
            ->and($result->access_start_date->format('Y-m-d'))->toBe('2025-01-01')
            ->and($result->access_end_date->format('Y-m-d'))->toBe('2025-12-31');
    });

    it('re-opens an expired enrollment and reconciles it as active, including future windows', function (bool $future): void {
        Queue::fake([App\Jobs\Provisioning\ProvisionEnrollmentProviderJob::class]);
        $this->travelTo($future ? '2025-12-30 12:00:00' : '2026-06-15 12:00:00');

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::EXPIRED,
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'revocation_status' => null,
        ]);
        $enrollment->forceFill([
            'provisioning_plan' => [
                'version'   => 1,
                'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']],
            ],
            'provisioning_data' => [
                'providers' => ['moodle' => [
                    'status' => 'success',
                    'data'   => ['moodle_user_id' => 42, 'moodle_username' => 'student', 'moodle_course_id' => 99],
                ]],
            ],
        ])->saveQuietly();

        $result = $this->action->handle($enrollment, EnrollmentUpdateData::from([
            'access_start_date' => '1404-10-11',
            'access_end_date'   => '1405-10-10',
            'notes'             => 'Extended.',
            'reason'            => 'Customer paid for an extension.',
        ]));

        expect($result->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
            ->and(app(EnrollmentAccessState::class)->hasEffectiveAccess($result))->toBe(! $future);

        $attempt = $enrollment->provisioningAttempts()->latest('id')->first();
        expect($attempt?->status->value)->toBe('queued')
            ->and($attempt?->failure_metadata['requested_status'])->toBe('active');
        Queue::assertPushed(App\Jobs\Provisioning\ProvisionEnrollmentProviderJob::class);
    })->with(['already started' => false, 'future start' => true]);

    it('rejects a conflicting date edit without saving its dates, status or audit note', function (): void {
        $this->travelTo('2026-06-15 12:00:00');
        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::EXPIRED,
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Keep original notes.',
        ]);
        $enrollment->forceFill([
            'provisioning_plan' => ['providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']]],
            'provisioning_data' => ['providers' => ['moodle' => [
                'status' => 'success',
                'data'   => ['moodle_user_id' => 42, 'moodle_username' => 'student', 'moodle_course_id' => 99],
            ]]],
        ])->saveQuietly();
        app(ProvisioningAttemptService::class)->queue($enrollment, ProvisioningTriggerEnum::MANUAL, provider: ProvisioningProviderEnum::MOODLE);

        $edit = EnrollmentUpdateData::from([
            'access_start_date' => '1404-10-11',
            'access_end_date'   => '1405-10-10',
            'notes'             => 'Do not persist.',
            'reason'            => 'Extension.',
        ]);
        expect(fn () => $this->action->handle($enrollment, $edit))->toThrow(ValidationException::class, __('messages.action_in_progress'));

        $current = $enrollment->fresh();
        expect($current->enrollment_status)->toBe(EnrollmentStatusEnum::EXPIRED)
            ->and($current->access_start_date->format('Y-m-d'))->toBe('2025-01-01')
            ->and($current->access_end_date->format('Y-m-d'))->toBe('2025-12-31')
            ->and($current->notes)->toBe('Keep original notes.')
            ->and($current->provisioningAttempts()->count())->toBe(1);
    });

    it('does not re-open a suspended enrollment when its dates are extended', function (): void {
        Queue::fake();
        $this->travelTo('2026-06-15 12:00:00');

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::SUSPENDED,
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'revocation_status' => null,
        ]);

        $result = $this->action->handle($enrollment, EnrollmentUpdateData::from([
            'access_start_date' => '1404-10-11',
            'access_end_date'   => '1405-10-10',
            'notes'             => null,
            'reason'            => 'Dates corrected.',
        ]));

        expect($result->enrollment_status)->toBe(EnrollmentStatusEnum::SUSPENDED);
    });
});
