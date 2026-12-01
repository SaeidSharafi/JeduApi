<?php

declare(strict_types=1);

use App\Enums\User\CivilIdTypeEnum;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Integrations\ImsService;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ]);
    $this->teacher = Teacher::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $this->courseCode = 'IMS-100';

    $this->customer($this->user);
});

// ─── Index (GET) ────────────────────────────────────────────────────────────

it('index returns grades list from IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getGrades')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::type('array'))
        ->andReturn([
            'course'     => [],
            'fields'     => [],
            'enrolments' => [['grade' => 95.5]],
        ]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades")
        ->assertOk()
        ->assertJsonPath('data.enrolments.0.grade', 95.5);
});

it('index returns course dates in jalali format', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getGrades')
        ->once()
        ->andReturn([
            'course'     => ['start_date' => '2026-03-21T00:00:00.000000Z', 'end_date' => '2026-03-22'],
            'fields'     => [],
            'enrolments' => [],
        ]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades")
        ->assertOk()
        ->assertJsonPath('data.course.start_date', '1405-01-01')
        ->assertJsonPath('data.course.end_date', '1405-01-02');
});

it('index passes query parameters to IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getGrades')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $params): bool {
            return ($params['occurrence_id'] ?? null) === '42';
        }))
        ->andReturn(['course' => [], 'fields' => [], 'enrolments' => []]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades?occurrence_id=42")
        ->assertOk();
});

it('index returns the unified course header with the grades payload', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('getGrades')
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
            'fields'     => [],
            'enrolments' => [],
        ]);

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades")
        ->assertOk()
        ->assertJsonPath('data.course.id', $this->courseCode)
        ->assertJsonPath('data.course.title', 'IMS Course')
        ->assertJsonPath('data.course.source', 'ims')
        ->assertJsonPath('data.course.term', 'Spring 1405')
        ->assertJsonPath('data.course.students_count', 5)
        ->assertJsonPath('data.course.instructors.0.name', 'IMS Instructor')
        ->assertJsonPath('data.course.capabilities.grades.enabled', true)
        ->assertJsonPath('data.course.capabilities.attendance.enabled', true)
        ->assertJsonPath('data.course.capabilities.sso.reason', 'no_sso_provider');
});

// ─── Store (POST single) ────────────────────────────────────────────────────

it('store creates a single grade via IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeGrade')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::type('array'))
        ->andReturn(['message' => 'Grade stored']);

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades", [
        'enrolment_id' => 1,
        'grades'       => ['math' => 88.5],
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Grade stored');
});

it('store validates payload', function (): void {
    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['enrolment_id', 'grades']);
});

// ─── Store Bulk (POST bulk) ─────────────────────────────────────────────────

it('storeBulk creates bulk grades via IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeBulkGrades')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::type('array'))
        ->andReturn(['message' => 'Grades stored']);

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/bulk", [
        'enrolments' => [
            ['id' => 1, 'grades' => ['math' => 95.5]],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.message', 'Grades stored');
});

it('storeBulk strips underscore-prefixed grade keys', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeBulkGrades')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, Mockery::on(function (array $payload): bool {
            $grades = $payload['enrolments'][0]['grades'];

            return ! isset($grades['_internal']) && isset($grades['math']);
        }))
        ->andReturn(['message' => 'Grades stored']);

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/bulk", [
        'enrolments' => [
            [
                'id'     => 1,
                'grades' => [
                    '_internal' => 'hidden-data',
                    'math'      => 95.5,
                ],
            ],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.message', 'Grades stored');
});

it('storeBulk returns 422 when IMS validation fails', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('storeBulkGrades')
        ->once()
        ->andThrow(new App\Exceptions\Integrations\UnrecoverableProvisioningException(
            'Validation failed',
            422,
            null,
            ['validation_errors' => ['course_code' => ['Invalid']]],
        ));

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/bulk", [
        'enrolments' => [
            ['id' => 1, 'grades' => ['math' => 95.5]],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_code']);
});

it('storeBulk validates payload', function (): void {
    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/bulk", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['enrolments']);
});

// ─── Destroy (DELETE) ──────────────────────────────────────────────────────

it('destroy deletes a grade via IMS', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldReceive('destroyGrade')
        ->once()
        ->with($this->courseCode, '1234567890', CivilIdTypeEnum::NATIONAL_CODE, 82)
        ->andReturn(['message' => 'deleted']);

    deleteJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/82")
        ->assertNoContent();
});

it('destroy rejects a non-numeric grade id', function (): void {
    $mockService = $this->mock(ImsService::class);
    $mockService->shouldNotReceive('destroyGrade');

    deleteJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/not-a-grade")
        ->assertNotFound();
});

// ─── Authentication ─────────────────────────────────────────────────────────

it('requires authenticated user for grades', function (): void {
    $this->app->get('auth')->forgetGuards();

    getJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades")
        ->assertUnauthorized();
});

it('requires authentication for store-grade', function (): void {
    $this->app->get('auth')->forgetGuards();

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades", [
        'enrolment_id' => 1,
        'grades'       => ['math' => 88.5],
    ])->assertUnauthorized();
});

it('requires authentication for storeBulk', function (): void {
    $this->app->get('auth')->forgetGuards();

    postJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/bulk", [
        'enrolments' => [
            ['id' => 1, 'grades' => ['math' => 95.5]],
        ],
    ])->assertUnauthorized();
});

it('requires authentication for destroy', function (): void {
    $this->app->get('auth')->forgetGuards();

    deleteJson("/api/v1/shop/teacher/courses/{$this->courseCode}/grades/82")
        ->assertUnauthorized();
});
