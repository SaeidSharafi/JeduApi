<?php

declare(strict_types=1);

use App\Contracts\Cache\CacheStore;
use App\Enums\System\SettingKeyEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use App\Services\Integrations\ImsService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $settings = $this->mock(SettingsService::class);
    $settings->shouldReceive('get')
        ->with(SettingKeyEnum::IMS, Mockery::any())
        ->andReturn([
            'enabled'  => true,
            'base_url' => 'https://ims.test',
            'api_key'  => 'ims-key',
            'timeout'  => 15,
        ]);
    $this->imsService = app(ImsService::class);
});

mutates(ImsService::class);

it('storeStudent succeeds on 200', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([
            'status'  => true,
            'message' => 'ok',
            'data'    => ['student_id' => 1001],
        ], 200),
    ]);

    $payload = [
        'first_name' => 'John',
        'last_name'  => 'Doe',
    ];

    $response = $this->imsService->storeStudent($payload);

    expect($response['status'])->toBeTrue()
        ->and($response['message'])->toBe('ok')
        ->and(data_get($response, 'data.student_id'))->toBe(1001);

    Http::assertSent(function ($request) use ($payload): bool {
        return $request->url() === 'https://ims.test/api/v2/student'
            && $request->hasHeader('Authorization', 'Bearer ims-key')
            && $request->data() === $payload;
    });
});

it('storeStudent returns array on success', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([
            'id' => 42,
        ], 200),
    ]);

    $response = $this->imsService->storeStudent([
        'first_name' => 'Jane',
    ]);

    expect($response)->toBeArray()
        ->and($response['id'])->toBe(42);
});

it('drops null optional fields before calling IMS', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response(['data' => ['student_id' => 5]], 200),
    ]);

    $this->imsService->storeStudent([
        'first_name'       => 'Jane',
        'gender'           => 1,
        'field_of_study'   => null,
        'education_level'  => null,
        'education_status' => null,
    ]);

    Http::assertSent(function ($request): bool {
        $data = $request->data();

        return $data['gender'] === 1
            && ! array_key_exists('field_of_study', $data)
            && ! array_key_exists('education_level', $data)
            && ! array_key_exists('education_status', $data);
    });
});

it('storeGrade submits the teacher identity and returns the IMS response', function (): void {
    config(['provisioning.providers.ims' => [
        'enabled'  => true,
        'base_url' => 'https://ims.test',
        'api_key'  => 'ims-key',
        'timeout'  => 15,
    ]]);
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-7/grade' => Http::response([
            'status' => true,
            'data'   => ['grade_id' => 82, 'score' => 91.5],
        ]),
    ]);
    $service = new ImsService(new SettingsService(app(CacheStore::class)));
    $payload = ['grades' => [['student_id' => 41, 'grade' => 91.5]]];

    $response = $service->storeGrade('IMS-7', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, $payload);

    expect($response)->toBe(['status' => true, 'data' => ['grade_id' => 82, 'score' => 91.5]]);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url()                                     === 'https://ims.test/api/v2/teacher/course/IMS-7/grade'
        && $request->hasHeader('Authorization', 'Bearer ims-key')
        && $request->hasHeader('X-Teacher-Civil-Id', '1234567890')
        && $request->hasHeader('X-Teacher-Civil-Id-Type', CivilIdTypeEnum::NATIONAL_CODE->value)
        && $request->data() === $payload);
});

it('maps storeGrade validation failures to the grade endpoint without sending another request', function (): void {
    config(['provisioning.providers.ims' => [
        'enabled'  => true,
        'base_url' => 'https://ims.test',
        'api_key'  => 'ims-key',
        'timeout'  => 15,
    ]]);
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-7/grade' => Http::response([
            'errors' => ['grades.0.grade' => ['The grade must be between 0 and 100.']],
        ], 422),
    ]);
    $service = new ImsService(new SettingsService(app(CacheStore::class)));

    try {
        $service->storeGrade('IMS-7', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, ['grades' => [['grade' => 101]]]);
        $this->fail('Expected UnrecoverableProvisioningException.');
    } catch (UnrecoverableProvisioningException $exception) {
        expect($exception->metaData)->toMatchArray([
            'http_status'       => 422,
            'endpoint'          => '/api/v2/teacher/course/IMS-7/grade',
            'validation_errors' => ['grades.0.grade' => ['The grade must be between 0 and 100.']],
        ]);
    }

    Http::assertSentCount(1);
});

it('storeStudent throws with metadata on 422', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([
            'errors' => [
                'national_code' => ['validation.unique'],
            ],
        ], 422),
    ]);

    try {
        $this->imsService->storeStudent(['national_code' => '1234567890']);
        $this->fail('Expected UnrecoverableProvisioningException');
    } catch (UnrecoverableProvisioningException $e) {
        expect($e->metaData['http_status'])->toBe(422);
        expect($e->metaData['endpoint'])->toBe('/api/v2/student');
        expect($e->metaData['validation_errors'])->toHaveKey('national_code');
        expect($e->metaData['validation_errors']['national_code'])->toContain('validation.unique');
        expect($e->metaData['raw_body_snippet'])->toBeString();
        expect(mb_strlen($e->metaData['raw_body_snippet']))->toBeLessThanOrEqual(500);
        expect($e->getMessage())->toContain('Validation failed on /api/v2/student');
    }
});

it('storeStudent throws with metadata on 500', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([], 500),
    ]);

    try {
        $this->imsService->storeStudent(['national_code' => '1234567890']);
        $this->fail('Expected RecoverableProvisioningException');
    } catch (RecoverableProvisioningException $e) {
        expect($e->metaData['http_status'])->toBe(500);
        expect($e->metaData['validation_errors'])->toBe([]);
        expect($e->getMessage())->toBe('HTTP 500 on /api/v2/student.');
    }
});

it('storeEnrollment throws with metadata on 422', function (): void {
    $user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ]);

    Http::fake([
        'https://ims.test/api/v2/enrollment/*' => Http::response([
            'errors' => [
                'course_code' => ['The selected course code is invalid.'],
            ],
        ], 422),
    ]);

    try {
        $this->imsService->storeEnrollment($user, ['course_code' => 'IMS-1']);
        $this->fail('Expected UnrecoverableProvisioningException');
    } catch (UnrecoverableProvisioningException $e) {
        expect($e->metaData['http_status'])->toBe(422);
        expect($e->metaData['endpoint'])->toBe('/api/v2/enrollment');
        expect($e->metaData['validation_errors'])->toHaveKey('course_code');
    }
});

it('recognizes only the IMS enrollment endpoint’s missing-student response as a missing learner', function (
    int $status,
    array $body,
    bool $learnerMissing,
): void {
    Http::fake(['https://ims.test/api/v2/enrollment/' => Http::response($body, $status)]);

    try {
        $this->imsService->storeEnrollment(User::factory()->make(), ['course_code' => 'IMS-1']);
        $this->fail('Expected IMS to reject the enrollment.');
    } catch (UnrecoverableProvisioningException $exception) {
        expect($exception->isUnknownLearner())->toBe($learnerMissing)
            ->and($exception->metaData['http_status'])->toBe($status);
    }
})->with([
    'missing student'  => [404, ['code' => 'student_not_found'], true],
    'other 404'        => [404, ['code' => 'course_not_found'], false],
    'invalid civil ID' => [422, ['errors' => ['civil_id' => ['Invalid civil ID.']]], false],
]);

it('storeEnrollment throws with metadata on 500', function (): void {
    $user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ]);

    Http::fake([
        'https://ims.test/api/v2/enrollment/*' => Http::response([], 500),
    ]);

    try {
        $this->imsService->storeEnrollment($user, ['course_code' => 'IMS-1']);
        $this->fail('Expected RecoverableProvisioningException');
    } catch (RecoverableProvisioningException $e) {
        expect($e->metaData['http_status'])->toBe(500);
        expect($e->getMessage())->toBe('HTTP 500 on /api/v2/enrollment.');
    }
});

it('raw_body_snippet sanitizes PII', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([
            'errors' => [
                'email'    => ['The email test@example.com has already been taken.'],
                'phone'    => ['The phone 09123456789 is invalid.'],
                'civil_id' => ['The civil_id 1234567890 must be unique.'],
            ],
        ], 422),
    ]);

    try {
        $this->imsService->storeStudent([
            'email'    => 'test@example.com',
            'phone'    => '09123456789',
            'civil_id' => '1234567890',
        ]);
        $this->fail('Expected UnrecoverableProvisioningException');
    } catch (UnrecoverableProvisioningException $e) {
        $snippet = $e->metaData['raw_body_snippet'];

        expect($snippet)->toContain('[REDACTED]');
        expect($snippet)->not->toContain('test@example.com');
        expect($snippet)->not->toContain('09123456789');
        expect($snippet)->not->toContain('1234567890');
    }
});

it('validation_errors values contain raw unsanitized messages', function (): void {
    Http::fake([
        'https://ims.test/api/v2/student' => Http::response([
            'errors' => [
                'email'    => ['The email test@example.com has already been taken.'],
                'phone'    => ['The phone 09123456789 is invalid.'],
                'civil_id' => ['The civil_id 1234567890 must be unique.'],
            ],
        ], 422),
    ]);

    try {
        $this->imsService->storeStudent([
            'email'    => 'test@example.com',
            'phone'    => '09123456789',
            'civil_id' => '1234567890',
        ]);
        $this->fail('Expected UnrecoverableProvisioningException');
    } catch (UnrecoverableProvisioningException $e) {
        $errors = $e->metaData['validation_errors'];

        expect($errors['email'][0])->toBe('The email test@example.com has already been taken.')
            ->and($errors['phone'][0])->toBe('The phone 09123456789 is invalid.')
            ->and($errors['civil_id'][0])->toBe('The civil_id 1234567890 must be unique.');
    }
});

it('throws when service used before configuration', function (): void {
    $settings = $this->mock(SettingsService::class);
    $settings->shouldReceive('get')
        ->with(SettingKeyEnum::IMS, Mockery::any())
        ->andReturn([]);

    $service = app(ImsService::class);

    expect(fn () => $service->storeStudent(['national_code' => '1234567890']))
        ->toThrow(UnrecoverableProvisioningException::class);
});

it('getAttendance succeeds and returns array', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/attendance*' => Http::response([
            'data' => ['course_name' => 'Excel', 'enrolments' => []],
        ], 200),
    ]);

    $response = $this->imsService->getAttendance('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE);

    expect($response)->toBeArray()
        ->and($response['data']['course_name'])->toBe('Excel');

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), '/api/v2/teacher/course/IMS-1/attendance')
            && $request->hasHeader('X-Teacher-Civil-Id', '1234567890')
            && $request->method() === 'GET';
    });
});

it('storeAttendance throws UnrecoverableProvisioningException on 422', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/attendance' => Http::response([
            'errors' => ['attendance_date' => ['The attendance date is required.']],
        ], 422),
    ]);

    try {
        $this->imsService->storeAttendance('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, []);
        $this->fail('Expected UnrecoverableProvisioningException');
    } catch (UnrecoverableProvisioningException $e) {
        expect($e->metaData['http_status'])->toBe(422);
        expect($e->metaData['validation_errors'])->toHaveKey('attendance_date');
    }
});

it('updateAttendance upserts through the IMS POST endpoint', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/attendance' => Http::response(['message' => 'ok'], 200),
    ]);

    $response = $this->imsService->updateAttendance('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, ['attendance_date' => '2024-01-01']);

    expect($response['message'])->toBe('ok');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST');
});

it('destroyAttendance succeeds', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/attendance' => Http::response(['message' => 'deleted'], 200),
    ]);

    $response = $this->imsService->destroyAttendance('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, ['attendance_date' => '2024-01-01']);
    expect($response['message'])->toBe('deleted');
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE');
});

it('getGrades and storeBulkGrades succeed', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/grade/bulk' => Http::response(['message' => 'ok'], 200),
        'https://ims.test/api/v2/teacher/course/IMS-1/grade*'     => Http::response(['data' => []], 200),
    ]);

    $getRes = $this->imsService->getGrades('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE);
    expect($getRes)->toHaveKey('data');

    $postRes = $this->imsService->storeBulkGrades('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, ['enrolments' => []]);
    expect($postRes['message'])->toBe('ok');
});

it('destroyGrade deletes a grade for a teacher', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/grade/82' => Http::response(['message' => 'deleted'], 200),
    ]);

    $response = $this->imsService->destroyGrade('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, 82);

    expect($response['message'])->toBe('deleted');

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url()                                     === 'https://ims.test/api/v2/teacher/course/IMS-1/grade/82'
        && $request->hasHeader('X-Teacher-Civil-Id', '1234567890')
        && $request->hasHeader('X-Teacher-Civil-Id-Type', 'national_code'));
});

it('storeEarlyLeave posts the reason to IMS', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/course/IMS-1/early-leave' => Http::response(['message' => 'stored'], 200),
    ]);

    $response = $this->imsService->storeEarlyLeave('IMS-1', '1234567890', CivilIdTypeEnum::NATIONAL_CODE, [
        'attendance_date'   => '2026-07-19',
        'attendance_id'     => 12,
        'left_early_reason' => 'Doctor appointment',
    ]);

    expect($response['message'])->toBe('stored');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url()                                     === 'https://ims.test/api/v2/teacher/course/IMS-1/early-leave'
        && $request->data()['attendance_id']                   === 12
        && $request->hasHeader('X-Teacher-Civil-Id', '1234567890'));
});

it('fetches a single enrollment grade report with the IMS student identity', function (): void {
    Http::fake([
        'https://ims.test/api/v2/enrollment/713/grade*' => Http::response([
            'data' => ['status' => 'passed', 'status_translated' => 'Passed', 'items' => []],
        ]),
    ]);

    $response = $this->imsService->getEnrollmentGradeReport(
        713,
        '1234567890',
        CivilIdTypeEnum::NATIONAL_CODE,
    );

    expect(data_get($response, 'data.status'))->toBe('passed');
    Http::assertSent(fn ($request): bool => $request->method() === 'GET'
        && $request->url()                                     === 'https://ims.test/api/v2/enrollment/713/grade?civil_id=1234567890&civil_id_type=national_code'
        && $request->hasHeader('Authorization', 'Bearer ims-key'));
});

it('getTeacherCourses returns course list', function (): void {
    Http::fake([
        'https://ims.test/api/v2/teacher/courses*' => Http::response([
            'data' => [
                ['code' => 'IMS-1', 'name' => 'Course 1', 'is_current' => true],
            ],
        ], 200),
    ]);

    $response = $this->imsService->getTeacherCourses('1234567890', CivilIdTypeEnum::NATIONAL_CODE);

    expect($response)->toHaveKey('data')
        ->and($response['data'][0]['code'])->toBe('IMS-1');

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), '/api/v2/teacher/courses')
            && $request->hasHeader('X-Teacher-Civil-Id', '1234567890')
            && $request->method() === 'GET';
    });
});
