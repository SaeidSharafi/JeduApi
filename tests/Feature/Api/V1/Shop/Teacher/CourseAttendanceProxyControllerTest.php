<?php

declare(strict_types=1);

use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Integrations\ImsService;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ]);
    $this->teacher = Teacher::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $this->courseCode = 'IMS-288-0002';

    $this->customer($this->user);
});

// ─── Index (GET) ────────────────────────────────────────────────────────────

it('index passes query parameters and returns service data', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getAttendance')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            return $payload['occurrence_id'] === 42;
        }))
        ->andReturn([
            'attendance_date'       => '2026-07-19',
            'course'                => ['code' => $this->courseCode, 'name' => 'IMS Course', 'start_date' => '2026-03-21'],
            'available_occurrences' => [['date' => '2026-07-19', 'label' => '1405-04-28 - 10:00']],
            'enrolments'            => [],
        ]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances?occurrence_id=42")
        ->assertOk()
        ->assertJsonPath('data.attendance_date', '1405-04-28')
        ->assertJsonPath('data.course.start_date', '1405-01-01')
        ->assertJsonPath('data.course.title', 'IMS Course')
        ->assertJsonPath('data.available_occurrences.0.date', '1405-04-28')
        ->assertJsonPath('data.available_occurrences.0.label', '1405-04-28 - 10:00');
});

it('returns the unified course header with the attendance payload', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getAttendance')
        ->once()
        ->andReturn([
            'course' => [
                'code'                   => $this->courseCode,
                'name'                   => 'IMS Course',
                'start_date'             => '2026-03-21',
                'end_date'               => '2026-06-21',
                'is_current'             => true,
                'lifecycle'              => 'in_progress',
                'delivery_mode'          => 'virtual',
                'term'                   => 'Spring 1405',
                'capacity'               => 20,
                'students_count'         => 5,
                'instructors'            => [['name' => 'IMS Instructor']],
                'has_grade_enabled'      => true,
                'has_attendance_enabled' => true,
            ],
            'enrolments' => [],
        ]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances")
        ->assertOk()
        ->assertJsonPath('data.course.id', $this->courseCode)
        ->assertJsonPath('data.course.title', 'IMS Course')
        ->assertJsonPath('data.course.source', 'ims')
        ->assertJsonPath('data.course.term', 'Spring 1405')
        ->assertJsonPath('data.course.students_count', 5)
        ->assertJsonPath('data.course.instructors.0.name', 'IMS Instructor')
        ->assertJsonPath('data.course.capabilities.attendance.enabled', true)
        ->assertJsonPath('data.course.capabilities.sso.reason', 'no_sso_provider');
});

// ─── Store (POST) ───────────────────────────────────────────────────────────

it('store converts valid jalali date and forwards to IMS', function (): void {
    $mockService = $this->mock(ImsService::class);

    // 1405/01/01 in Jalali is 2026-03-21 in Gregorian
    $mockService->shouldReceive('storeAttendance')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            return $payload['attendance_date']    === '2026-03-21'
                && $payload['occurrence_id']      === 10
                && count($payload['attendances']) === 1;
        }))
        ->andReturn(['message' => 'Attendance stored']);

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        'attendance_date' => '1405/01/01', // Valid past Jalali Date
        'occurrence_id'   => 10,
        'attendances'     => [
            ['enrolment_id' => 1, 'attend_status' => -1],
        ],
    ])
        ->assertOk()
        ->assertJsonFragment(['message' => 'Attendance stored']);
});

it('store fails validation on invalid jalali date', function (): void {
    $this->mock(ImsService::class)->shouldNotReceive('storeAttendance');

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        // Bahman (11th month) only has 30 days
        'attendance_date' => '1405/11/31',
        'occurrence_id'   => null,
        'attendances'     => [],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attendance_date', 'attendances']);
});

it('store fails validation if jalali date is in the future', function (): void {
    $this->mock(ImsService::class)->shouldNotReceive('storeAttendance');

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        // 1406/01/01 is March 2027 (Future date)
        'attendance_date' => '1406/01/01',
        'occurrence_id'   => null,
        'attendances'     => [
            ['enrolment_id' => 1, 'attend_status' => 1],
        ],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attendance_date']);
});

it('store returns 422 when IMS validation fails', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeAttendance')
        ->once()
        ->andThrow(new UnrecoverableProvisioningException(
            'Validation failed',
            422,
            null,
            ['validation_errors' => ['attendance_date' => ['Required']]],
        ));

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        'attendance_date' => '1405/01/01',
        'occurrence_id'   => null,
        'attendances'     => [
            ['enrolment_id' => 1, 'attend_status' => 1],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['attendance_date']);
});

// ─── Update (PUT) ───────────────────────────────────────────────────────────

it('update converts valid jalali date and forwards to IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('updateAttendance')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            return $payload['attendance_date'] === '2026-03-21';
        }))
        ->andReturn(['message' => 'Attendance updated']);

    putJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/1", [
        'attendance_date' => '1405/01/01',
        'occurrence_id'   => null,
        'attendances'     => [
            ['enrolment_id' => 1, 'attend_status' => 1],
        ],
    ])->assertOk();
});

it('update returns 422 when IMS validation fails', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('updateAttendance')
        ->once()
        ->andThrow(new UnrecoverableProvisioningException(
            'Validation failed',
            422,
            null,
            ['validation_errors' => ['attendance_date' => ['Required']]],
        ));

    putJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/1", [
        'attendance_date' => '1405/01/01',
        'occurrence_id'   => null,
        'attendances'     => [
            ['enrolment_id' => 1, 'attend_status' => 1],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['attendance_date']);
});

// ─── Destroy (DELETE) ──────────────────────────────────────────────────────

it('destroy calls service and returns result', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('destroyAttendance')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            return $payload['attendance_date'] === '2026-03-21' && $payload['occurrence_id'] === null;
        }))
        ->andReturn(['message' => 'Attendance deleted']);

    deleteJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        'attendance_date' => '1405-01-01',
        'occurrence_id'   => null,
    ])
        ->assertOk()
        ->assertJsonFragment(['message' => 'Attendance deleted']);
});

// ─── Early Leave ────────────────────────────────────────────────────────────

it('stores an early leave via IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeEarlyLeave')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            return $payload['attendance_id']     === 12
                && $payload['attendance_date']   === '2026-07-19'
                && $payload['left_early_reason'] === 'Doctor appointment';
        }))
        ->andReturn(['message' => 'stored']);

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/early-leave", [
        'attendance_date'   => '1405-04-28',
        'attendance_id'     => 12,
        'left_early_reason' => 'Doctor appointment',
    ])
        ->assertOk()
        ->assertJsonPath('data.message', 'stored');
});

it('validates the early leave payload', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldNotReceive('storeEarlyLeave');

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/early-leave", [
        'attendance_date' => '1405-04-28',
        'attendance_id'   => 12,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['left_early_reason']);
});

it('returns 404 when the IMS attendance does not exist', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeEarlyLeave')
        ->once()
        ->andThrow(new UnrecoverableProvisioningException('Not found', 404));

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/early-leave", [
        'attendance_date'   => '1405-04-28',
        'attendance_id'     => 12,
        'left_early_reason' => 'Doctor appointment',
    ])->assertNotFound();
});

// ─── Authentication ─────────────────────────────────────────────────────────

it('blocks unauthenticated users from attendance endpoints', function (): void {
    $this->app->get('auth')->forgetGuards();

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances")
        ->assertUnauthorized();

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances", [
        'attendance_date' => '1405/01/01',
        'occurrence_id'   => null,
        'attendances'     => [],
    ])->assertUnauthorized();

    putJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances/1", [
        'attendance_date' => '1405/01/01',
        'occurrence_id'   => null,
        'attendances'     => [],
    ])->assertUnauthorized();

    deleteJson("/api/v1/shop/teacher/courses/{$this->courseCode}/attendances")
        ->assertUnauthorized();
});
