<?php

declare(strict_types=1);

use App\Actions\Shop\Student\GetEnrollmentDetailAction;
use App\Contracts\Integrations\ImsClientContract;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Api\Shop\Student\CourseController;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Jobs\Provisioning\SyncLmsEightProgressJob;
use App\Jobs\Provisioning\SyncMoodleProgressJob;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Product;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use Illuminate\Http\Client\ConnectionException;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(GetEnrollmentDetailAction::class, CourseController::class);

beforeEach(function (): void {
    $this->customer();
});

// ─── Ownership ───────────────────────────────────────────────────────────────

it('returns 404 for non-owner enrollment on show', function (): void {
    $other      = App\Models\User::factory()->create();
    $enrollment = createEnrollment($other, DeliveryMethodEnum::LMS_MOODLE);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertNotFound()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_found')]);
});

it('returns enrollment detail for owner', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.uuid', $enrollment->uuid);
});

it('shows the duration-derived access end when staff set none', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => 30,
        'details_json'     => ['moodle_course_id' => 99],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.access_start_date', '1404-10-11 00:00:00')
        ->assertJsonPath('data.access_end_date', '1404-11-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.starts_at', '1404-10-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.ends_at', '1404-11-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.is_unlimited', false);
});

it('shows no access end when the access window is unlimited', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => null,
        'details_json'     => ['moodle_course_id' => 99],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'access_start_date' => null,
        'access_end_date'   => null,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.access_start_date', null)
        ->assertJsonPath('data.access_end_date', null)
        ->assertJsonPath('data.delivery_access.access.starts_at', null)
        ->assertJsonPath('data.delivery_access.access.ends_at', null)
        ->assertJsonPath('data.delivery_access.access.is_unlimited', true);
});

it('distinguishes the intended extension from its lapsed confirmed window', function (): void {
    $this->travelTo('2026-02-15 12:00:00');
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
        'provisioning_data' => [
            'reconciliation' => ['status' => 'failed'],
            'providers'      => ['moodle' => [
                'status' => 'success',
                'data'   => [
                    'moodle_user_id'   => 42,
                    'moodle_username'  => 'nc0012345678',
                    'moodle_course_id' => 99,
                ],
                'window' => [
                    'start' => '2025-12-31T20:30:00Z',
                    'end'   => '2026-01-31T20:29:59Z',
                ],
            ]],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.access_start_date', '1404-10-11 00:00:00')
        ->assertJsonPath('data.access_end_date', verta(Carbon\Carbon::parse('2026-03-01'))->format('Y-m-d H:i:s'))
        ->assertJsonPath('data.delivery_access.access.starts_at', '1404-10-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.ends_at', verta(Carbon\Carbon::parse('2026-03-01'))->format('Y-m-d H:i:s'))
        ->assertJsonPath('data.delivery_access.confirmed_access.ends_at', '1404-11-11 00:00:00')
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.delivery_access.access.is_unlimited', false);
});

it('falls back to the resolver when the provider stored no window', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => 30,
        'details_json'     => ['moodle_course_id' => 99],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['moodle' => [
            'status' => 'success',
            'data'   => [
                'moodle_user_id'   => 42,
                'moodle_username'  => 'nc0012345678',
                'moodle_course_id' => 99,
            ],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.access_start_date', '1404-10-11 00:00:00')
        ->assertJsonPath('data.access_end_date', '1404-11-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.starts_at', '1404-10-11 00:00:00')
        ->assertJsonPath('data.delivery_access.access.ends_at', '1404-11-11 00:00:00');
});

it('keeps the panel readable when the access window is impossible', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => null,
        'details_json'     => ['moodle_course_id' => 99],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'access_start_date' => '2026-06-01',
        'access_end_date'   => '2026-01-01',
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.access_start_date', '1405-03-11 00:00:00')
        ->assertJsonPath('data.access_end_date', '1404-10-11 00:00:00');
});

it('keeps lms_eight access pending until the provider provisions the enrollment', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.type', DeliveryMethodEnum::LMS_EIGHT->value)
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.delivery_access.course_url', null);

    $enrollment->forceFill(['provisioning_data' => ['providers' => ['lms_eight' => [
        'status' => 'success',
        'data'   => [
            'lms_username'  => 'nc0012345678',
            'lms_course_id' => 88,
            'course_url'    => 'https://window.eight.ir/learn/88',
        ],
    ]]]])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.delivery_access.course_url', 'https://window.eight.ir/learn/88');
});

it('derives the expired status before the sweep runs across delivery methods', function (
    DeliveryMethodEnum $method,
    string $routeName,
    bool $seminar,
): void {
    $enrollment = createEnrollment(
        $this->user,
        $method,
        productableType: $seminar ? App\Enums\Product\ProductableEnum::SEMINAR : App\Enums\Product\ProductableEnum::COURSE,
    );
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
    ])->saveQuietly();

    $this->travelTo('2026-06-15 12:00:00');

    $this->getJson(route($routeName, ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::EXPIRED->value);
})->with([
    'moodle'    => [DeliveryMethodEnum::LMS_MOODLE, 'api.v1.shop.student.courses.show', false],
    'lms eight' => [DeliveryMethodEnum::LMS_EIGHT, 'api.v1.shop.student.courses.show', false],
    'seminar'   => [DeliveryMethodEnum::LIVE_SESSION_NILIROOM, 'api.v1.shop.student.seminars.show', true],
]);

it('reports provider-window delivery access as not ready after expiry before the sweep', function (
    DeliveryMethodEnum $method,
    string $provider,
): void {
    $enrollment = createEnrollment($this->user, $method);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
        'provisioning_data' => ['providers' => [$provider => ['status' => 'success']]],
    ])->saveQuietly();

    $this->travelTo('2026-06-15 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::EXPIRED->value);
})->with([
    'moodle'    => [DeliveryMethodEnum::LMS_MOODLE, 'moodle'],
    'lms eight' => [DeliveryMethodEnum::LMS_EIGHT, 'lms_eight'],
]);

it('keeps unlimited provider-window delivery access ready', function (DeliveryMethodEnum $method, string $provider): void {
    $enrollment = createEnrollment($this->user, $method);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => [$provider => [
            'status' => 'success',
            'data'   => $provider === 'moodle'
                ? ['moodle_user_id' => 42, 'moodle_username' => 'nc0012345678', 'moodle_course_id' => 99]
                : ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
            'window' => ['start' => '2025-12-31T20:30:00Z', 'end' => null],
        ]]],
    ])->saveQuietly();

    $this->travelTo('2036-01-01 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::ACTIVE->value);
})->with([
    'moodle'    => [DeliveryMethodEnum::LMS_MOODLE, 'moodle'],
    'lms eight' => [DeliveryMethodEnum::LMS_EIGHT, 'lms_eight'],
]);

it('does not offer a live-session entry after expiry', function (
    DeliveryMethodEnum $method,
    array $details,
    array $providers,
): void {
    $option = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => $method->value,
        'fulfillment_type' => fulfillmentTypeFor($method),
        'product_id'       => Product::factory()->withCourse(),
        'details_json'     => $details,
    ]);
    $enrollment = createEnrollment($this->user, $method, deliveryOption: $option);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
        'provisioning_data' => ['providers' => $providers],
    ])->saveQuietly();

    $this->travelTo('2026-06-15 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::EXPIRED->value);
})->with([
    'niliroom' => [DeliveryMethodEnum::LIVE_SESSION_NILIROOM, ['nili_room_id' => 'room-1'], []],
    'skyroom'  => [DeliveryMethodEnum::LIVE_SESSION_SKYROOM, [], ['skyroom' => ['status' => 'success']]],
]);

it('hides direct-download files and refuses the download after expiry', function (): void {
    [$enrollment, $asset] = expiredDirectDownloadEnrollment($this->user);
    $enrollment->forceFill([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
    ])->saveQuietly();

    $this->travelTo('2026-06-15 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::EXPIRED->value)
        ->assertJsonCount(0, 'data.files');

    $this->getJson(route('api.v1.shop.student.digital-assets.download', [
        'enrollment'   => $enrollment->uuid,
        'digitalAsset' => $asset->uuid,
    ]))
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __('messages.enrollments.access_expired')]);
});

it('keeps unlimited direct-download files available', function (): void {
    [$enrollment] = expiredDirectDownloadEnrollment($this->user);
    $enrollment->forceFill([
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
    ])->saveQuietly();

    $this->travelTo('2036-01-01 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::ACTIVE->value)
        ->assertJsonCount(1, 'data.files');
});

it('keeps unlimited live-session access working', function (
    DeliveryMethodEnum $method,
    array $details,
): void {
    $option = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => $method->value,
        'fulfillment_type' => fulfillmentTypeFor($method),
        'product_id'       => Product::factory()->withCourse(),
        'details_json'     => $details,
    ]);
    $enrollment = createEnrollment($this->user, $method, deliveryOption: $option);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['skyroom' => ['status' => 'success']]],
    ])->saveQuietly();

    $this->travelTo('2036-01-01 12:00:00');

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.enrollment_status.value', App\Enums\EnrollmentStatusEnum::ACTIVE->value);
})->with([
    'niliroom' => [DeliveryMethodEnum::LIVE_SESSION_NILIROOM, ['nili_room_id' => 'room-1']],
    'skyroom'  => [DeliveryMethodEnum::LIVE_SESSION_SKYROOM, []],
]);

it('reports IMS course grade values only when an eligible grade report is available', function (array $case): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => false,
        'details_json'     => $case['course_code'] === null ? [] : ['ims_course_code' => $case['course_code']],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => null,
        'revocation_status' => null,
        'provisioning_data' => $case['ims_enrollment_id'] === null ? [] : ['providers' => ['ims' => ['data' => [
            'ims_enrollment_id' => $case['ims_enrollment_id'],
        ]]]],
    ])->saveQuietly();
    $this->user->forceFill([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ])->save();

    $this->mock(ImsClientContract::class, function ($mock) use ($case): void {
        if ($case['check_ready']) {
            $mock->shouldReceive('isReady')->once()->andReturn($case['service_ready']);
        }

        if ($case['service_ready'] && $case['ims_enrollment_id'] !== null) {
            $gradeCheck = $mock->shouldReceive('getEnrollmentGradeReport')
                ->once()
                ->with($case['ims_enrollment_id'], '1234567890', CivilIdTypeEnum::NATIONAL_CODE);

            if ($case['response'] instanceof Throwable) {
                $gradeCheck->andThrow($case['response']);
            } else {
                $gradeCheck->andReturn($case['response']);
            }
        } else {
            $mock->shouldNotReceive('getEnrollmentGradeReport');
        }
    });

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    expect($response->json('data.grade_info.state'))->toBe($case['state'])
        ->and($response->json('data.grade_info.report'))->toBe($case['report'])
        ->and($response->json('data.delivery_access.course_grade'))->toBeNull();
})->with([
    'grade available' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 80, 'pass_grade' => 60, 'is_passed' => true,
            ]],
        ]], 'state' => 'available', 'report' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 80.0, 'pass_grade' => 60.0, 'is_passed' => true,
            ]],
        ],
    ]],
    'persisted IMS enrollment after config cleared' => [[
        'course_code'   => null, 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 0, 'pass_grade' => 0, 'is_passed' => true,
            ]],
        ]], 'state' => 'available', 'report' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 0.0, 'pass_grade' => 0.0, 'is_passed' => true,
            ]],
        ],
    ]],
    'grade pending' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'none', 'status_translated' => 'No grade', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => null, 'pass_grade' => 60, 'is_passed' => null,
            ]],
        ]], 'state' => 'pending', 'report' => null,
    ]],
    'failed grade is still available to review' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'rejected', 'status_translated' => 'Rejected', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 40, 'pass_grade' => 60, 'is_passed' => false,
            ]],
        ]], 'state' => 'available', 'report' => [
            'status' => 'rejected', 'status_translated' => 'Rejected', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 40.0, 'pass_grade' => 60.0, 'is_passed' => false,
            ]],
        ],
    ]],
    'decimal grade and pass threshold are preserved' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 87.5, 'pass_grade' => 82.25, 'is_passed' => true,
            ]],
        ]], 'state' => 'available', 'report' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => 87.5, 'pass_grade' => 82.25, 'is_passed' => true,
            ]],
        ],
    ]],
    'grade without a pass threshold is preserved' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'participation', 'label' => 'Participation', 'value' => 72.5, 'pass_grade' => null, 'is_passed' => null,
            ]],
        ]], 'state' => 'available', 'report' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'participation', 'label' => 'Participation', 'value' => 72.5, 'pass_grade' => null, 'is_passed' => null,
            ]],
        ],
    ]],
    'partial report is available' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'incomplete', 'status_translated' => 'Incomplete', 'items' => [
                ['name' => 'midterm', 'label' => 'Midterm', 'value' => 80, 'pass_grade' => 60, 'is_passed' => true],
                ['name' => 'final', 'label' => 'Final', 'value' => null, 'pass_grade' => 60, 'is_passed' => null],
            ],
        ]], 'state' => 'available', 'report' => [
            'status' => 'incomplete', 'status_translated' => 'Incomplete', 'items' => [
                ['name' => 'midterm', 'label' => 'Midterm', 'value' => 80.0, 'pass_grade' => 60.0, 'is_passed' => true],
                ['name' => 'final', 'label' => 'Final', 'value' => null, 'pass_grade' => 60.0, 'is_passed' => null],
            ],
        ],
    ]],
    'upstream malformed' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => ['status' => 'unknown', 'status_translated' => 'Unknown', 'items' => []]],
        'state'         => 'unavailable', 'report' => null,
    ]],
    'upstream malformed item value' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => ['data' => [
            'status' => 'passed', 'status_translated' => 'Passed', 'items' => [[
                'name' => 'final', 'label' => 'Final', 'value' => '80', 'pass_grade' => 60, 'is_passed' => true,
            ]],
        ]], 'state' => 'unavailable', 'report' => null,
    ]],
    'upstream failure' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => new RecoverableProvisioningException('IMS unavailable.'), 'state' => 'unavailable', 'report' => null,
    ]],
    'upstream enrollment not found' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => new UnrecoverableProvisioningException('IMS enrollment not found.'), 'state' => 'unavailable', 'report' => null,
    ]],
    'upstream connection failure' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => true, 'response' => new ConnectionException('IMS connection failed.'), 'state' => 'unavailable', 'report' => null,
    ]],
    'configured course without persisted enrollment' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => null, 'check_ready' => false,
        'service_ready' => false, 'response' => null, 'state' => 'unavailable', 'report' => null,
    ]],
    'no IMS course configured' => [[
        'course_code'   => null, 'ims_enrollment_id' => null, 'check_ready' => false,
        'service_ready' => false, 'response' => null, 'state' => 'not_supported', 'report' => null,
    ]],
    'IMS service not ready' => [[
        'course_code'   => 'IMS-COURSE-1', 'ims_enrollment_id' => 713, 'check_ready' => true,
        'service_ready' => false, 'response' => null, 'state' => 'unavailable', 'report' => null,
    ]],
]);

it('does not check IMS grade availability when enrollment access is ineligible', function (array $accessState): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'product_id'       => Product::factory()->withCourse(),
        'details_json'     => ['ims_course_code' => 'IMS-COURSE-1'],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);
    $enrollment->forceFill(array_merge($accessState, [
        'provisioning_data' => ['providers' => ['ims' => ['data' => ['ims_enrollment_id' => 713]]]],
    ]))->saveQuietly();
    $this->mock(ImsClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('isReady');
        $mock->shouldNotReceive('getEnrollmentGradeReport');
    });

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.grade_info.state', 'locked');
})->with([
    'future access'  => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => Carbon\CarbonImmutable::today('Asia/Tehran')->addDay()]],
    'revoked access' => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => today(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::REVOKED]],
]);

it('locks IMS grade availability while survey results are locked without calling IMS', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => true,
        'survey_url'       => null,
        'details_json'     => ['ims_course_code' => 'IMS-COURSE-1'],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);
    $this->mock(ImsClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('getEnrollmentGradeReport');
    });

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.results_locked', true)
        ->assertJsonPath('data.grade_info.state', 'locked')
        ->assertJsonPath('data.grade_info.report', null);
});

it('locks course results while a required survey is still being prepared', function (): void {
    $course         = Course::factory()->create(['provides_certificate' => true]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->create([
            'productable_type' => $course->getMorphClass(),
            'productable_id'   => $course->id,
        ])->id,
        'survey_required' => true,
        'survey_url'      => null,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill(['provisioning_data' => ['providers' => ['moodle' => ['sync' => [
        'course_grade' => 'A',
        'activities'   => [['cmid' => 7, 'name' => 'Quiz', 'type' => 'quiz', 'url' => '/quiz', 'state' => 1, 'score' => '95']],
    ]]]]])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'awaiting_survey')
        ->assertJsonPath('data.survey_block.results_locked', true)
        ->assertJsonPath('data.survey_block.message', __('messages.enrollments.survey_awaiting'))
        ->assertJsonPath('data.delivery_access.course_grade', null)
        ->assertJsonPath('data.quizzes.0.score', null)
        ->assertJsonPath('data.certificate_info.is_available', false)
        ->assertJsonPath('data.certificate_info.certificate_url', null);
});

it('returns the exact delivery option survey state and unlocks stored results after completion', function (): void {
    $course         = Course::factory()->create(['provides_certificate' => true]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->create([
            'productable_type' => $course->getMorphClass(),
            'productable_id'   => $course->id,
        ])->id,
        'survey_required' => true,
        'survey_url'      => null,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'survey_completed_at' => now(),
        'enrollment_status'   => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date'   => null,
        'revocation_status'   => null,
        'provisioning_data'   => ['providers' => ['moodle' => ['sync' => [
            'course_grade' => 'A',
            'activities'   => [['cmid' => 7, 'name' => 'Quiz', 'type' => 'quiz', 'url' => '/quiz', 'state' => 1, 'score' => '95']],
        ]]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'completed')
        ->assertJsonPath('data.survey_block.results_locked', false)
        ->assertJsonPath('data.delivery_access.course_grade', 'A')
        ->assertJsonPath('data.quizzes.0.score', '95')
        ->assertJsonPath('data.certificate_info.is_available', true);
});

it('resolves survey state and URL independently for sibling delivery options', function (): void {
    $product        = Product::factory()->withCourse()->create();
    $awaitingOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'product_id'       => $product->id,
        'survey_required'  => true,
        'survey_url'       => null,
    ]);
    $pendingOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => $product->id,
        'survey_required'  => true,
        'survey_url'       => 'https://survey.example.test/online',
    ]);
    $awaiting = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $awaitingOption);
    $pending  = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $pendingOption);
    $pending->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => today(),
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $awaiting->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'awaiting_survey')
        ->assertJsonPath('data.survey_block.url', null);
    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $pending->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'pending')
        ->assertJsonPath('data.survey_block.results_locked', true)
        ->assertJsonPath('data.survey_block.url', fn (?string $url): bool => str_starts_with($url ?? '', 'https://survey.example.test/online?'));
});

it('keeps configured survey state pending when access suppresses the link', function (array $accessState): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => true,
        'survey_url'       => 'https://survey.example.test/restricted',
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill($accessState)->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'pending')
        ->assertJsonPath('data.survey_block.results_locked', true)
        ->assertJsonPath('data.survey_block.url', null)
        ->assertJsonPath('data.survey_block.message', null);
})->with([
    'future access'    => ['accessState' => ['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => Carbon\CarbonImmutable::today('Asia/Tehran')->addDay()]],
    'awaiting payment' => ['accessState' => ['enrollment_status' => App\Enums\EnrollmentStatusEnum::AWAITING_PAYMENT, 'access_start_date' => today()]],
    'suspended'        => ['accessState' => ['enrollment_status' => App\Enums\EnrollmentStatusEnum::SUSPENDED, 'access_start_date' => today()]],
    'revoked'          => ['accessState' => ['enrollment_status' => App\Enums\EnrollmentStatusEnum::CANCELLED, 'access_start_date' => today(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::REVOKED]],
]);

it('returns a stable encoded bearer link for the exact PDO after access starts', function (): void {
    $course = Course::factory()->create([
        'full_name' => 'دوره & پیشرفته',
    ]);
    $product = Product::factory()->create([
        'name'             => 'نام محصول + سطح دو',
        'slug'             => 'product-canonical-slug',
        'productable_type' => $course->getMorphClass(),
        'productable_id'   => $course->id,
    ]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'product_id'      => $product->id,
        'survey_required' => true,
        'survey_url'      => 'https://survey.example.test/form?utm_source=mail&enrollment_token=forged&product_slug=wrong-slug&product_name=wrong&course_name=wrong&product_type=seminar#finish',
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::EXPIRED,
        'access_start_date' => today()->subDays(3),
        'access_end_date'   => today()->subDay(),
        'revocation_status' => null,
    ])->saveQuietly();
    expect(filled($enrollment->fresh()->survey_token))->toBeTrue();
    $enrollment->forceFill(['survey_token' => null, 'survey_token_digest' => null])->saveQuietly();

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'pending');
    $url   = $response->json('data.survey_block.url');
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    $stored = $enrollment->fresh();

    expect($parts['fragment'] ?? null)->toBe('finish')
        ->and($query['utm_source'] ?? null)->toBe('mail')
        ->and($query['product_slug'] ?? null)->toBe('product-canonical-slug')
        ->and($query['product_name'] ?? null)->toBe('نام محصول + سطح دو')
        ->and($query['course_name'] ?? null)->toBe('دوره & پیشرفته')
        ->and($query['product_type'] ?? null)->toBe('course')
        ->and($query['enrollment_token'] ?? null)->not->toBe('forged')
        ->and($query['enrollment_token'] ?? '')->toMatch('/^[a-f0-9]{64}$/')
        ->and(array_values($query))->not->toContain((string) $enrollment->id)
        ->and($url)->not->toContain($enrollment->uuid)
        ->and(array_values($query))->not->toContain((string) $deliveryOption->id)
        ->and(array_values($query))->not->toContain((string) $product->id);
    expect(hash_equals((string) $stored->survey_token, (string) ($query['enrollment_token'] ?? '')))->toBeTrue()
        ->and($stored->survey_token_digest === hash('sha256', (string) $stored->survey_token))->toBeTrue()
        ->and($stored->toArray())->not->toHaveKey('survey_token')
        ->and($stored->toArray())->not->toHaveKey('survey_token_digest');

    $enrollment->productDeliveryOption->product->update(['name' => 'renamed product', 'slug' => 'renamed-slug']);
    $enrollment->productDeliveryOption->update(['survey_url' => 'https://survey.example.test/replaced?source=latest']);
    $again = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()->json('data.survey_block.url');
    parse_str(parse_url($again, PHP_URL_QUERY) ?: '', $againQuery);

    expect($againQuery['enrollment_token'] ?? null)->toBe($query['enrollment_token'])
        ->and($againQuery['product_slug'] ?? null)->toBe('renamed-slug')
        ->and($againQuery['product_name'] ?? null)->toBe('renamed product')
        ->and($againQuery['source'] ?? null)->toBe('latest')
        ->and(parse_url($again, PHP_URL_PATH))->toBe('/replaced');
});

it('supports a shared survey URL across PDOs with distinct enrollment tokens', function (): void {
    $product         = Product::factory()->withCourse()->create();
    $deliveryOptions = collect([DeliveryMethodEnum::IN_PERSON, DeliveryMethodEnum::LMS_MOODLE])
        ->map(fn (DeliveryMethodEnum $method): App\Models\ProductDeliveryOption => App\Models\ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'delivery_method'  => $method,
            'fulfillment_type' => fulfillmentTypeFor($method),
            'survey_required'  => true,
            'survey_url'       => 'https://survey.example.test/shared?utm_campaign=fall',
        ]));
    $enrollments = $deliveryOptions->map(function (App\Models\ProductDeliveryOption $deliveryOption): Enrollment {
        $enrollment = createEnrollment($this->user, $deliveryOption->delivery_method, deliveryOption: $deliveryOption);
        $enrollment->forceFill([
            'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
            'access_start_date' => today(),
        ])->saveQuietly();

        return $enrollment;
    });

    $tokens = $enrollments->map(function (Enrollment $enrollment): string {
        $url = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
            ->assertOk()->json('data.survey_block.url');
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);

        expect(parse_url($url, PHP_URL_PATH))->toBe('/shared')
            ->and($query['utm_campaign'] ?? null)->toBe('fall');

        return (string) ($query['enrollment_token'] ?? '');
    });

    expect($tokens->unique()->count())->toBe(2);
});

it('provides an optional survey link without applying the results gate', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => false,
        'survey_url'       => 'https://survey.example.test/optional?source=demo',
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => today(),
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'not_required')
        ->assertJsonPath('data.survey_block.results_locked', false)
        ->assertJsonPath('data.survey_block.url', fn (?string $url): bool => str_starts_with($url ?? '', 'https://survey.example.test/optional?source=demo&'));
});

it('uses the Seminar product and readable name in its survey link', function (): void {
    $seminar = App\Models\Seminar::factory()->create(['full_name' => 'Seminar readable name']);
    $product = Product::factory()->create([
        'name'             => 'Seminar catalog product',
        'slug'             => 'seminar-product-slug',
        'productable_type' => $seminar->getMorphClass(),
        'productable_id'   => $seminar->id,
    ]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'product_id'      => $product->id,
        'delivery_method' => DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
        'survey_required' => true,
        'survey_url'      => 'https://survey.example.test/seminar',
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LIVE_SESSION_NILIROOM, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => today(),
    ])->saveQuietly();

    $response = $this->getJson(route('api.v1.shop.student.seminars.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();
    parse_str(parse_url($response->json('data.survey_block.url'), PHP_URL_QUERY) ?: '', $query);

    expect($query['product_slug'] ?? null)->toBe('seminar-product-slug')
        ->and($query['product_name'] ?? null)->toBe('Seminar catalog product')
        ->and($query['course_name'] ?? null)->toBe('Seminar readable name')
        ->and($query['product_type'] ?? null)->toBe('seminar');
});

it('does not provide a survey link before access starts or for restricted enrollments', function (array $attributes): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => true,
        'survey_url'       => 'https://survey.example.test/form',
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill($attributes)->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.url', null);
})->with([
    'future access'      => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => Carbon\CarbonImmutable::today('Asia/Tehran')->addDay()]],
    'awaiting payment'   => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::AWAITING_PAYMENT, 'access_start_date' => today()->subDay()]],
    'suspended'          => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::SUSPENDED, 'access_start_date' => today()->subDay()]],
    'cancelled'          => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::CANCELLED, 'access_start_date' => today()->subDay()]],
    'revoked'            => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::EXPIRED, 'access_start_date' => today()->subDay(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::REVOKED]],
    'revocation pending' => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => today()->subDay(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::PENDING]],
]);

it('treats an optional survey as not required even when it has no URL or completion', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'product_id'       => Product::factory()->withCourse(),
        'survey_required'  => false,
        'survey_url'       => null,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'not_required')
        ->assertJsonPath('data.survey_block.results_locked', false)
        ->assertJsonPath('data.survey_block.url', null);
});

// ─── Delivery access ─────────────────────────────────────────────────────────

it('show returns moodle delivery_access for lms_moodle enrollment', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, provisioning: true);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk()
        ->assertJsonStructure(['data' => ['delivery_access', 'files', 'quizzes']]);
    $access = $response->json('data.delivery_access');
    expect($access)
        ->toHaveKey('type')
        ->and($access)->toHaveKey('is_ready')
        ->and($access)->toHaveKey('access')
        ->and($access)->toHaveKey('course_url')
        ->and($access)->toHaveKey('completed')
        ->and($access)->toHaveKey('course_grade');
});

it('shows lms eight progress, completion, grade and modules from the stored sync', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => [
                'lms_username'  => 'nc0012345678',
                'lms_course_id' => 88,
                'course_url'    => 'https://window.eight.ir/learn/88',
            ],
            'sync' => [
                'synced_at'        => now()->toIso8601String(),
                'progress_percent' => 42.5,
                'completed'        => false,
                'course_grade'     => 78.25,
                'modules'          => [
                    [
                        'id'               => 'lesson_1',
                        'type'             => 'lesson',
                        'title'            => 'Lesson 1',
                        'status'           => 'completed',
                        'progress_percent' => 100.0,
                        'grade_percent'    => null,
                        'url'              => 'https://window.eight.ir/learn/88/lesson_1',
                    ],
                    [
                        'id'               => 'quiz_1',
                        'type'             => 'quiz',
                        'title'            => 'Quiz 1',
                        'status'           => 'attempted',
                        'progress_percent' => null,
                        'grade_percent'    => 65.0,
                        'url'              => 'https://window.eight.ir/learn/88/quiz_1',
                    ],
                ],
            ],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.progress_percent', 42.5)
        ->assertJsonPath('data.delivery_access.completed', false)
        ->assertJsonPath('data.delivery_access.course_grade', '78.25')
        ->assertJsonPath('data.delivery_access.modules.0.id', 'lesson_1')
        ->assertJsonPath('data.delivery_access.modules.0.type', 'lesson')
        ->assertJsonPath('data.delivery_access.modules.0.title', 'Lesson 1')
        ->assertJsonPath('data.delivery_access.modules.0.status', 'completed')
        ->assertJsonPath('data.delivery_access.modules.0.progress_percent', 100.0)
        ->assertJsonPath('data.delivery_access.modules.0.url', 'https://window.eight.ir/learn/88/lesson_1')
        ->assertJsonPath('data.delivery_access.modules.1.id', 'quiz_1')
        ->assertJsonPath('data.delivery_access.modules.1.status', 'attempted')
        ->assertJsonPath('data.delivery_access.modules.1.progress_percent', null)
        ->assertJsonPath('data.delivery_access.modules.1.grade_percent', 65.0)
        ->assertJsonPath('data.delivery_access.modules.1.url', 'https://window.eight.ir/learn/88/quiz_1');
});

it('keeps lms eight results unavailable without failing the page when no sync is stored', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => [
                'lms_username'  => 'nc0012345678',
                'lms_course_id' => 88,
                'course_url'    => 'https://window.eight.ir/learn/88',
            ],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.delivery_access.progress_percent', null)
        ->assertJsonPath('data.delivery_access.completed', null)
        ->assertJsonPath('data.delivery_access.course_grade', null)
        ->assertJsonPath('data.delivery_access.modules', null);
});

it('formats a non-null lms eight grade and keeps a missing grade null', function (?float $storedGrade, ?string $expected): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
            'sync'   => [
                'synced_at'        => now()->toIso8601String(),
                'progress_percent' => 10.0,
                'completed'        => false,
                'course_grade'     => $storedGrade,
                'modules'          => [],
            ],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.course_grade', $expected);
})->with([
    'missing grade stays null'            => [null, null],
    'integer grade has no decimals'       => [80.0, '80'],
    'fractional grade keeps its decimals' => [78.25, '78.25'],
]);

it('redacts every lms eight course result while the survey locks results', function (): void {
    $course         = Course::factory()->create(['provides_certificate' => true]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
        'product_id'       => Product::factory()->create([
            'productable_type' => $course->getMorphClass(),
            'productable_id'   => $course->id,
        ])->id,
        'survey_required' => true,
        'survey_url'      => null,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
            'sync'   => [
                'synced_at'        => now()->toIso8601String(),
                'progress_percent' => 42.5,
                'completed'        => false,
                'course_grade'     => 78.25,
                'modules'          => [[
                    'id'               => 'quiz_1',
                    'type'             => 'quiz',
                    'title'            => 'Quiz 1',
                    'status'           => 'attempted',
                    'progress_percent' => null,
                    'grade_percent'    => 65.0,
                    'url'              => 'https://window.eight.ir/learn/88/quiz_1',
                ]],
            ],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.results_locked', true)
        ->assertJsonPath('data.delivery_access.course_grade', null)
        ->assertJsonPath('data.delivery_access.completed', null)
        ->assertJsonPath('data.delivery_access.progress_percent', null)
        ->assertJsonPath('data.delivery_access.modules', null);

    $list = $this->getJson(route('api.v1.shop.student.courses.index'))->assertOk();
    expect($list->json('data.data.0.provisioning_data.providers.lms_eight'))->not->toHaveKey('sync');

    $enrollment->forceFill(['survey_completed_at' => now()])->saveQuietly();
    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonPath('data.data.0.provisioning_data.providers.lms_eight.sync.modules.0.grade_percent', 65);

    // Redaction is a read-time concern: the stored sync block is untouched.
    expect(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.sync.progress_percent'))
        ->toBe(42.5)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.sync.modules.0.id'))
        ->toBe('quiz_1');
});

it('withholds expired SpotPlayer credentials from the course detail and list', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => now()->subMonth()->toDateString(),
        'access_end_date'   => now()->subDay()->toDateString(),
        'provisioning_data' => ['providers' => ['spotplayer' => [
            'status' => 'success',
            'data'   => ['spot_id' => 'spot-course', 'license_key' => 'secret', 'player_url' => 'https://app.spotplayer.ir/license'],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.delivery_access.license_key', null)
        ->assertJsonPath('data.delivery_access.player_url', null);

    $list = $this->getJson(route('api.v1.shop.student.courses.index'))->assertOk();
    expect($list->json('data.data.0.provisioning_data.providers.spotplayer.data'))
        ->not->toHaveKey('license_key')
        ->not->toHaveKey('player_url');
});

it('show returns spotplayer delivery_access for video_platform_spotplayer enrollment', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk()
        ->assertJsonStructure(['data' => ['delivery_access', 'files', 'quizzes']]);
    $access = $response->json('data.delivery_access');
    expect($access)->toHaveKey('type')
        ->and($access)->toHaveKey('is_ready')
        ->and($access)->toHaveKey('access')
        ->and($access)->toHaveKey('license_key')
        ->and($access)->toHaveKey('player_url');
});

it('show returns in_person delivery_access for in_person enrollment', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk()
        ->assertJsonStructure(['data' => ['delivery_access', 'files', 'quizzes']]);
    $access = $response->json('data.delivery_access');
    expect($access)->toHaveKey('type')
        ->and($access)->toHaveKey('is_ready')
        ->and($access)->toHaveKey('access')
        ->and($access)->toHaveKey('address')
        ->and($access)->toHaveKey('map_url');
});

it('show returns direct_download delivery_access for direct_download enrollment', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::DIRECT_DOWNLOAD);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk()
        ->assertJsonStructure(['data' => ['delivery_access', 'files', 'quizzes']]);
    $access = $response->json('data.delivery_access');
    expect($access)->toHaveKey('type')
        ->and($access)->toHaveKey('access');
});

it('exposes one normalized access block for every delivery method', function (DeliveryMethodEnum $deliveryMethod): void {
    $enrollment = createEnrollment($this->user, $deliveryMethod);
    $enrollment->forceFill([
        'access_start_date' => null,
        'access_end_date'   => null,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.type', $deliveryMethod->value)
        ->assertJsonPath('data.delivery_access.access.starts_at', null)
        ->assertJsonPath('data.delivery_access.access.ends_at', null)
        ->assertJsonPath('data.delivery_access.access.is_unlimited', true);
})->with([
    'direct download' => [DeliveryMethodEnum::DIRECT_DOWNLOAD],
    'in person'       => [DeliveryMethodEnum::IN_PERSON],
    'lms moodle'      => [DeliveryMethodEnum::LMS_MOODLE],
    'lms eight'       => [DeliveryMethodEnum::LMS_EIGHT],
    'spotplayer'      => [DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER],
    'niliroom'        => [DeliveryMethodEnum::LIVE_SESSION_NILIROOM],
    'skyroom'         => [DeliveryMethodEnum::LIVE_SESSION_SKYROOM],
]);

// ─── certificate_info ────────────────────────────────────────────────────────

it('certificate_info is null when productable does not provide certificate', function (): void {
    // DigitalAsset has no provides_certificate; Course factory has it as random bool
    // Force a Course with provides_certificate = false
    $course     = Course::factory()->create(['provides_certificate' => false]);
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk();
    expect($response->json('data.certificate_info.is_available'))->toBeFalse()
        ->and($response->json('data.certificate_info.provides_certificate'))->toBeFalse()
        ->and($response->json('data.certificate_info.certificate_url'))->toBeNull();
});

it('reports seminar certificate capability independently of availability', function (bool $providesCertificate): void {
    $seminar    = App\Models\Seminar::factory()->create(['provides_certificate' => $providesCertificate]);
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LIVE_SESSION_NILIROOM, $seminar);
    $enrollment->productDeliveryOption->forceFill(['survey_required' => true, 'survey_url' => null])->save();

    $this->getJson(route('api.v1.shop.student.seminars.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.certificate_info.provides_certificate', $providesCertificate)
        ->assertJsonPath('data.certificate_info.is_available', false);
})->with([
    'supports certificates'         => [true],
    'does not support certificates' => [false],
]);

it('certificate_info is_available false when survey_completed_at is null', function (): void {
    $course     = Course::factory()->create(['provides_certificate' => true]);
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);
    $enrollment->productDeliveryOption->forceFill(['survey_required' => true, 'survey_url' => null])->save();
    $enrollment->survey_completed_at = null;
    $enrollment->save();

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk();
    expect($response->json('data.certificate_info.provides_certificate'))->toBeTrue()
        ->and($response->json('data.certificate_info.is_available'))->toBeFalse();
});

it('certificate_info is_available true when survey_completed_at is set', function (): void {
    $course     = Course::factory()->create(['provides_certificate' => true]);
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);
    $enrollment->forceFill([
        'survey_completed_at' => now(),
        'enrollment_status'   => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date'   => null,
        'revocation_status'   => null,
    ])->saveQuietly();

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]));

    $response->assertOk();
    expect($response->json('data.certificate_info.provides_certificate'))->toBeTrue()
        ->and($response->json('data.certificate_info.is_available'))->toBeTrue();
});

it('keeps certificate information unavailable after survey completion when the enrollment is not eligible', function (array $state): void {
    $course     = Course::factory()->create(['provides_certificate' => true]);
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);
    $enrollment->forceFill([
        'survey_completed_at' => now(),
        ...$state,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.certificate_info.is_available', false)
        ->assertJsonPath('data.certificate_info.provides_certificate', true)
        ->assertJsonPath('data.certificate_info.certificate_url', null);
})->with([
    'future access'      => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => Carbon\CarbonImmutable::today('Asia/Tehran')->addDay(), 'revocation_status' => null]],
    'awaiting payment'   => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::AWAITING_PAYMENT, 'access_start_date' => null, 'revocation_status' => null]],
    'suspended'          => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::SUSPENDED, 'access_start_date' => today()->subDay(), 'revocation_status' => null]],
    'refunded'           => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::CANCELLED, 'access_start_date' => today()->subDay(), 'revocation_status' => null]],
    'revocation pending' => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE, 'access_start_date' => today()->subDay(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::PENDING]],
    'revoked'            => [['enrollment_status' => App\Enums\EnrollmentStatusEnum::EXPIRED, 'access_start_date' => today()->subDay(), 'revocation_status' => App\Enums\EnrollmentRevocationStatusEnum::REVOKED]],
]);

it('keeps certificate availability for an active enrollment with no start date when its survey is optional', function (): void {
    $course         = Course::factory()->create(['provides_certificate' => true]);
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'product_id'      => Product::factory()->for($course, 'productable')->create()->id,
        'survey_required' => false,
        'survey_url'      => null,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'enrollment_status'   => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date'   => null,
        'survey_completed_at' => null,
        'revocation_status'   => null,
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.survey_block.state', 'not_required')
        ->assertJsonPath('data.certificate_info.is_available', true)
        ->assertJsonPath('data.certificate_info.certificate_url', null);
});

// ─── SWR dispatch ────────────────────────────────────────────────────────────

it('show dispatches SyncMoodleProgressJob (rate-limited) for provisioned moodle enrollment', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $moodleCourseId = 999;
    $moodleUserId   = 888;

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'details_json'     => ['moodle_course_id' => $moodleCourseId],
        'product_id'       => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle' => [
                    'data' => [
                        'moodle_user_id' => $moodleUserId,
                        'course_info'    => [
                            'visible'    => true,
                            'name'       => 'Test Course',
                            'course_url' => null,
                            'completed'  => false,
                        ],
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncMoodleProgressJob::class);
});

it('show dispatches SyncLmsEightProgressJob (rate-limited) for provisioned lms eight enrollment', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
        ]]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncLmsEightProgressJob::class);
});

it('show does not dispatch SyncLmsEightProgressJob when lms eight is not provisioned', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => ['status' => 'pending']]],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertNotPushed(SyncLmsEightProgressJob::class);
});

it('show does not dispatch SyncLmsEightProgressJob twice within the decay window', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
        ]]],
    ])->saveQuietly();

    $url = route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]);

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncLmsEightProgressJob::class, 1);
});

it('show dispatches SyncMoodleProgressJob for moodle_quiz enrollment with provider key', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $moodleCourseId = 777;
    $moodleUserId   = 666;

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        'details_json'     => ['moodle_quiz_course_id' => $moodleCourseId],
        'product_id'       => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle_quiz' => [
                    'data' => [
                        'moodle_user_id' => $moodleUserId,
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncMoodleProgressJob::class, function (SyncMoodleProgressJob $job) use ($enrollment, $moodleCourseId, $moodleUserId): bool {
        $reflection   = new ReflectionClass($job);
        $enrollmentId = $reflection->getProperty('enrollmentId');
        $moodleCourse = $reflection->getProperty('moodleCourseId');
        $moodleUser   = $reflection->getProperty('moodleUserId');
        $providerKey  = $reflection->getProperty('providerKey');

        $enrollmentId->setAccessible(true);
        $moodleCourse->setAccessible(true);
        $moodleUser->setAccessible(true);
        $providerKey->setAccessible(true);

        return $enrollmentId->getValue($job) === $enrollment->id
            && $moodleCourse->getValue($job) === $moodleCourseId
            && $moodleUser->getValue($job)   === $moodleUserId
            && $providerKey->getValue($job)  === 'moodle_quiz';
    });
});

it('show does not dispatch SWR job for non-moodle enrollment', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertNotPushed(SyncMoodleProgressJob::class);
});

it('show does not dispatch SWR job for moodle enrollment without provisioning data', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'details_json'     => ['moodle_course_id' => 777],
        'product_id'       => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    // Has course_info so show doesn't 500, but moodle_user_id is absent so SWR is skipped
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle' => [
                    'data' => [
                        'course_info' => [
                            'visible'    => true,
                            'name'       => 'Test Course',
                            'course_url' => null,
                            'completed'  => false,
                        ],
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertNotPushed(SyncMoodleProgressJob::class);
});

it('show does not dispatch SyncMoodleProgressJob twice within decay window', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $moodleCourseId = 999;
    $moodleUserId   = 888;

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'details_json'     => ['moodle_course_id' => $moodleCourseId],
        'product_id'       => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle' => [
                    'data' => [
                        'moodle_user_id' => $moodleUserId,
                        'course_info'    => [
                            'visible'    => true,
                            'name'       => 'Test Course',
                            'course_url' => null,
                            'completed'  => false,
                        ],
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $url = route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]);

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncMoodleProgressJob::class, 1);
});

it('show dispatches SyncMoodleProgressJob when the moodle_quiz course id is a numeric string', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::IN_PERSON),
        // details_json is an untyped JSON column, so an admin-entered id may arrive as a string.
        'details_json' => ['moodle_quiz_course_id' => '777'],
        'product_id'   => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle_quiz' => [
                    'data' => [
                        'moodle_user_id' => 666,
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertPushed(SyncMoodleProgressJob::class);
});

it('show does not dispatch SyncMoodleProgressJob when the moodle course id is not positive', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'details_json'     => ['moodle_course_id' => 0],
        'product_id'       => Product::factory()->withCourse(),
    ]);

    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill([
        'provisioning_data' => [
            'providers' => [
                'moodle' => [
                    'data' => [
                        'moodle_user_id' => 888,
                    ],
                ],
            ],
        ],
    ])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk();

    Illuminate\Support\Facades\Queue::assertNotPushed(SyncMoodleProgressJob::class);
});

// ─── Review info ─────────────────────────────────────────────────────────────

it('reports the review in review_info for a live review', function (App\Enums\Content\ReviewStatusEnum $status): void {
    $course     = Course::factory()->create();
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);

    App\Models\Review::factory()->create([
        'user_id'         => $this->user->id,
        'reviewable_type' => $course->getMorphClass(),
        'reviewable_id'   => $course->id,
        'rating'          => 4,
        'title'           => 'Good course',
        'comment'         => 'Learned a lot.',
        'status'          => $status,
    ]);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.review_info.has_reviewed', true)
        ->assertJsonPath('data.review_info.review.rating', 4)
        ->assertJsonPath('data.review_info.review.title', 'Good course')
        ->assertJsonPath('data.review_info.review.comment', 'Learned a lot.')
        ->assertJsonPath('data.review_info.review.status.value', $status->value);
})->with([
    App\Enums\Content\ReviewStatusEnum::PENDING,
    App\Enums\Content\ReviewStatusEnum::APPROVED,
]);

it('reports no review in review_info after the review was rejected', function (): void {
    $course     = Course::factory()->create();
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);

    App\Models\Review::factory()->create([
        'user_id'         => $this->user->id,
        'reviewable_type' => $course->getMorphClass(),
        'reviewable_id'   => $course->id,
        'status'          => App\Enums\Content\ReviewStatusEnum::REJECTED,
    ]);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.review_info.has_reviewed', false)
        ->assertJsonPath('data.review_info.review', null);
});

it('does not report another customer review in review_info', function (): void {
    $course     = Course::factory()->create();
    $enrollment = createEnrollmentForProductable($this->user, DeliveryMethodEnum::LMS_MOODLE, $course);

    App\Models\Review::factory()->create([
        'user_id'         => App\Models\User::factory()->create()->id,
        'reviewable_type' => $course->getMorphClass(),
        'reviewable_id'   => $course->id,
        'status'          => App\Enums\Content\ReviewStatusEnum::APPROVED,
    ]);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.review_info.has_reviewed', false)
        ->assertJsonPath('data.review_info.review', null);
});

// ─── Removed route ───────────────────────────────────────────────────────────

it('moodle update patch route returns 404', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);

    $this->patchJson("/api/v1/shop/my-courses/{$enrollment->uuid}/moodle/update")
        ->assertNotFound();
});

// ─── Helpers ─────────────────────────────────────────────────────────────────

/**
 * Create enrollment with a specific productable already attached to the product.
 */
function createEnrollmentForProductable(
    App\Models\User $customer,
    DeliveryMethodEnum $deliveryMethod,
    mixed $productable,
): Enrollment {
    $product = Product::factory()->create([
        'productable_type' => $productable->getMorphClass(),
        'productable_id'   => $productable->id,
    ]);

    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => $deliveryMethod->value,
        'fulfillment_type' => fulfillmentTypeFor($deliveryMethod),
        'product_id'       => $product->id,
    ]);

    return createEnrollment($customer, $deliveryMethod, deliveryOption: $deliveryOption);
}

it('provisions an lms eight purchase and reports the panel ready with its course url', function (): void {
    $deliveryOption = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => 30,
        'details_json'     => ['lms_course_id' => 88],
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_EIGHT, deliveryOption: $deliveryOption);
    $this->user->forceFill([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ])->save();
    $enrollment->forceFill([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => today()->subDay(),
        'access_end_date'   => null,
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [['provider' => 'lms_eight', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ])->saveQuietly();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once();
    $client->shouldReceive('grantCourseAccess')->once();
    $client->shouldReceive('listActiveCourses')->once()
        ->andReturn([['id' => '88', 'url' => 'https://window.eight.ir/learn/88']]);
    // The panel read path also dispatches the progress sync; this test is about provisioning.
    $client->shouldReceive('isReady')->andReturnFalse();

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(App\Services\Provisioning\ProviderIdentityService::class),
    );

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.type', DeliveryMethodEnum::LMS_EIGHT->value)
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.delivery_access.course_url', 'https://window.eight.ir/learn/88');
});

/**
 * A direct-download enrollment whose product is a course with one attached asset.
 *
 * The student course surface only serves course productables, so a direct
 * download is modelled as a course carrying the downloadable asset.
 *
 * @return array{0: Enrollment, 1: App\Models\DigitalAsset}
 */
function expiredDirectDownloadEnrollment(App\Models\User $customer): array
{
    $course = Course::factory()->create();
    $asset  = App\Models\DigitalAsset::factory()->create();
    $course->digitalAssets()->attach($asset->id);

    $product = Product::factory()->create([
        'productable_type' => $course->getMorphClass(),
        'productable_id'   => $course->id,
    ]);
    $option = App\Models\ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::DIRECT_DOWNLOAD->value,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::DIRECT_DOWNLOAD),
        'product_id'       => $product->id,
    ]);

    $enrollment = createEnrollment($customer, DeliveryMethodEnum::DIRECT_DOWNLOAD, deliveryOption: $option);
    $enrollment->forceFill(['enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE])->saveQuietly();

    return [$enrollment, $asset];
}
