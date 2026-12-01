<?php

declare(strict_types=1);

use App\Contracts\Integrations\ImsClientContract;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Carbon;

use function Pest\Laravel\getJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE,
    ]);
    $this->teacher = Teacher::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->customer($this->user);
});

/**
 * @param  array<int, array<string, mixed>>  $courses
 */
function bindTeacherImsCourses(array $courses, bool $ready = true): void
{
    $mock = Mockery::mock(ImsClientContract::class);
    $mock->shouldReceive('isReady')->andReturn($ready);

    if ($ready) {
        $mock->shouldReceive('getTeacherCourses')->andReturn(['data' => $courses]);
    } else {
        $mock->shouldNotReceive('getTeacherCourses');
    }

    app()->instance(ImsClientContract::class, $mock);
}

/**
 * @param  array<string, mixed>  $details
 * @param  array<string, mixed>  $attributes
 */
function teacherCourseOption(
    Teacher $teacher,
    array $details = [],
    array $attributes = [],
    ?Product $product = null,
): ProductDeliveryOption {
    $product ??= Product::factory()->withCourse()->create();

    $productDeliveryOption = ProductDeliveryOption::factory()
        ->for($product)
        ->create(array_merge([
            'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
            'details_json'     => $details,
        ], $attributes));

    $productDeliveryOption->teachers()->attach($teacher);

    return $productDeliveryOption;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function imsTeacherCourse(string $code, array $overrides = []): array
{
    return array_merge([
        'id'                     => 1,
        'code'                   => $code,
        'name'                   => 'Course '.$code,
        'start_date'             => '2026-03-21',
        'end_date'               => '2026-06-21',
        'is_current'             => false,
        'lifecycle'              => 'completed',
        'delivery_mode'          => 'virtual',
        'term'                   => 'Spring 1405',
        'capacity'               => 30,
        'students_count'         => 10,
        'instructors'            => [['name' => 'IMS Instructor']],
        'has_grade_enabled'      => true,
        'has_attendance_enabled' => true,
    ], $overrides);
}

// ─── Merge and header ───────────────────────────────────────────────────────

it('merges IMS and Shop courses into the unified header', function (): void {
    $shopTerm = Term::factory()->create(['name' => 'Shop Term']);
    $product  = Product::factory()->withCourse()->create([
        'name'    => 'Shop Course',
        'slug'    => 'shop-course',
        'term_id' => $shopTerm->id,
    ]);

    $bothPdo = teacherCourseOption(
        $this->teacher,
        ['ims_course_code' => 'IMS-1'],
        ['capacity' => 25, 'enrolled_count' => 3],
        $product,
    );
    $shopOnlyProduct = Product::factory()->withCourse()->create(['term_id' => $shopTerm->id]);
    $shopOnlyPdo     = teacherCourseOption($this->teacher, [], ['enrolled_count' => 0], $shopOnlyProduct);

    $this->mock(ImsClientContract::class, function ($mock): void {
        $mock->shouldReceive('isReady')->andReturnTrue();
        $mock->shouldReceive('getTeacherCourses')
            ->once()
            ->with('1234567890', CivilIdTypeEnum::NATIONAL_CODE, [])
            ->andReturn(['data' => [
                imsTeacherCourse('IMS-1'),
                imsTeacherCourse('IMS-2'),
            ]]);
    });

    $response = getJson(route('api.v1.shop.teacher.courses.index'))->assertOk();

    $rows = collect($response->json('data.data'))->keyBy('id');

    expect($rows)->toHaveCount(3)
        ->and($rows['IMS-1']['source'])->toBe('shop_ims')
        ->and($rows['IMS-1']['title'])->toBe('Course IMS-1')
        ->and($rows['IMS-1']['term'])->toBe('Spring 1405')
        ->and($rows['IMS-1']['students_count'])->toBe(10)
        ->and($rows['IMS-1']['capacity'])->toBe(30)
        ->and($rows['IMS-1']['product_delivery_option_uuid'])->toBe($bothPdo->uuid)
        ->and($rows['IMS-1']['instructors'][0]['name'])->toBe($this->teacher->first_name.' '.$this->teacher->last_name)
        ->and($rows['IMS-2']['source'])->toBe('ims')
        ->and($rows['IMS-2']['product_delivery_option_uuid'])->toBeNull()
        ->and($rows[$shopOnlyPdo->uuid]['source'])->toBe('shop')
        ->and($rows[$shopOnlyPdo->uuid]['students_count'])->toBe(0)
        ->and($rows[$shopOnlyPdo->uuid]['term'])->toBe('Shop Term')
        ->and($rows[$shopOnlyPdo->uuid]['public_url'])->toContain('/courses/')
        ->and($rows['IMS-1']['start_date'])->toBe('1405-01-01')
        ->and($response->json('metadata.ims_available'))->toBeTrue();
});

it('flags a shop-only course as not linked to the IMS', function (): void {
    $productDeliveryOption = teacherCourseOption($this->teacher, [], ['enrolled_count' => 4]);

    bindTeacherImsCourses([]);

    $row = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->firstWhere('id', $productDeliveryOption->uuid);

    expect($row['code'])->toBeNull()
        ->and($row['capabilities']['grades'])->toMatchArray([
            'enabled' => false,
            'reason'  => 'not_linked_to_ims',
        ])
        ->and($row['capabilities']['attendance'])->toMatchArray([
            'enabled' => false,
            'reason'  => 'not_linked_to_ims',
        ])
        ->and($row['capabilities']['sso'])->toMatchArray([
            'enabled'  => true,
            'provider' => 'moodle',
            'reason'   => null,
        ]);
});

it('flags an IMS-only course with its IMS capabilities', function (): void {
    bindTeacherImsCourses([imsTeacherCourse('IMS-9')]);

    $row = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->firstWhere('id', 'IMS-9');

    expect($row['source'])->toBe('ims')
        ->and($row['title'])->toBe('Course IMS-9')
        ->and($row['status'])->toBe('completed')
        ->and($row['delivery_method'])->toBe('online')
        ->and($row['term'])->toBe('Spring 1405')
        ->and($row['students_count'])->toBe(10)
        ->and($row['capacity'])->toBe(30)
        ->and($row['instructors'][0]['name'])->toBe('IMS Instructor')
        ->and($row['public_url'])->toBeNull()
        ->and($row['thumbnail_url'])->toBeNull()
        ->and($row['capabilities']['grades']['enabled'])->toBeTrue()
        ->and($row['capabilities']['attendance']['enabled'])->toBeTrue()
        ->and($row['capabilities']['sso'])->toMatchArray([
            'enabled'  => false,
            'provider' => null,
            'reason'   => 'no_sso_provider',
        ]);
});

it('flips SSO off when the delivery method is not an SSO provider', function (): void {
    teacherCourseOption($this->teacher, [], [
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'fulfillment_type' => FulfillmentTypeEnum::IN_PERSON_SERVICE,
    ]);

    bindTeacherImsCourses([]);

    $row = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->first();

    expect($row['delivery_method'])->toBe('in_person')
        ->and($row['capabilities']['sso'])->toMatchArray([
            'enabled'  => false,
            'provider' => null,
            'reason'   => 'no_sso_provider',
        ]);
});

it('disables grade and attendance writes for an archived course but keeps SSO provider support', function (): void {
    $productDeliveryOption = teacherCourseOption($this->teacher, ['ims_course_code' => 'IMS-ARCH']);

    bindTeacherImsCourses([
        imsTeacherCourse('IMS-ARCH', ['lifecycle' => 'archived']),
    ]);

    $row = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->firstWhere('id', 'IMS-ARCH');

    expect($row['status'])->toBe('archived')
        ->and($row['capabilities']['grades']['reason'])->toBe('course_archived')
        ->and($row['capabilities']['attendance']['reason'])->toBe('course_archived')
        ->and($row['capabilities']['sso']['enabled'])->toBeTrue()
        ->and($row['capabilities']['sso']['provider'])->toBe('moodle')
        ->and($row['product_delivery_option_uuid'])->toBe($productDeliveryOption->uuid);
});

it('reports why the IMS capability is off', function (): void {
    $this->mock(ImsClientContract::class, function ($mock): void {
        $mock->shouldReceive('isReady')->andReturnTrue();
        $mock->shouldReceive('getTeacherCourses')->andReturn(['data' => [
            imsTeacherCourse('IMS-NO-GRADE', ['has_grade_enabled' => false, 'has_attendance_enabled' => false]),
        ]]);
    });

    $row = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->firstWhere('id', 'IMS-NO-GRADE');

    expect($row['capabilities']['grades']['reason'])->toBe('grades_not_configured')
        ->and($row['capabilities']['attendance']['reason'])->toBe('attendance_not_available');
});

it('marks capabilities as unavailable when the IMS cannot be read', function (): void {
    teacherCourseOption($this->teacher, ['ims_course_code' => 'IMS-1']);

    $this->mock(ImsClientContract::class, function ($mock): void {
        $mock->shouldReceive('isReady')->andReturnTrue();
        $mock->shouldReceive('getTeacherCourses')
            ->andThrow(new RecoverableProvisioningException('IMS unavailable'));
    });

    $response = getJson(route('api.v1.shop.teacher.courses.index'))->assertOk();
    $row      = collect($response->json('data.data'))->first();

    expect($response->json('metadata.ims_available'))->toBeFalse()
        ->and($row['capabilities']['grades']['reason'])->toBe('ims_unavailable')
        ->and($row['capabilities']['attendance']['reason'])->toBe('ims_unavailable');
});

it('distinguishes a missing student count from zero', function (): void {
    teacherCourseOption($this->teacher, [], ['enrolled_count' => 0]);

    bindTeacherImsCourses([
        imsTeacherCourse('IMS-NULL', ['students_count' => null]),
        imsTeacherCourse('IMS-ZERO', ['students_count' => 0]),
    ]);

    $rows = collect(getJson(route('api.v1.shop.teacher.courses.index'))->assertOk()->json('data.data'))
        ->keyBy('id');

    expect($rows->firstWhere('source', 'shop')['students_count'])->toBe(0)
        ->and($rows['IMS-NULL']['students_count'])->toBeNull()
        ->and($rows['IMS-ZERO']['students_count'])->toBe(0);
});

// ─── Filters and pagination ────────────────────────────────────────────────

it('filters the merged list by period and name', function (): void {
    teacherCourseOption($this->teacher, ['ims_course_code' => 'IMS-CURRENT'], ['available_to' => Carbon::now()->addMonth()]);

    bindTeacherImsCourses([
        imsTeacherCourse('IMS-CURRENT', ['is_current' => true, 'lifecycle' => 'in_progress']),
        imsTeacherCourse('IMS-PAST'),
    ]);

    $current = collect(getJson(route('api.v1.shop.teacher.courses.index', ['period' => 'current']))
        ->assertOk()
        ->json('data.data'))->pluck('id');

    expect($current)->toContain('IMS-CURRENT')
        ->not->toContain('IMS-PAST');

    $filtered = collect(getJson(route('api.v1.shop.teacher.courses.index', [
        'filter' => ['name' => 'IMS-CURRENT'],
    ]))->assertOk()->json('data.data'));

    expect($filtered)->toHaveCount(1)
        ->and($filtered->first()['id'])->toBe('IMS-CURRENT');
});

it('paginates the merged list without duplicating or skipping rows', function (): void {
    foreach (range(1, 2) as $index) {
        teacherCourseOption(
            $this->teacher,
            ['start_date' => '2026-03-21'],
            ['available_to' => Carbon::now()->subDay()],
        );
    }

    bindTeacherImsCourses([
        imsTeacherCourse('IMS-A'),
        imsTeacherCourse('IMS-B'),
        imsTeacherCourse('IMS-C'),
    ]);

    $firstPage = getJson(route('api.v1.shop.teacher.courses.index', ['per_page' => 2]))
        ->assertOk()
        ->assertJsonPath('data.total', 5)
        ->assertJsonPath('data.last_page', 3)
        ->json('data.data');

    $secondPage = getJson(route('api.v1.shop.teacher.courses.index', ['per_page' => 2, 'page' => 2]))
        ->assertOk()
        ->json('data.data');

    $firstIds  = collect($firstPage)->pluck('id');
    $secondIds = collect($secondPage)->pluck('id');

    expect($firstIds->intersect($secondIds))->toBeEmpty()
        ->and($firstIds->merge($secondIds)->unique())->toHaveCount(4);
});

// ─── Detail ────────────────────────────────────────────────────────────────

it('shows a shop-only course by delivery option uuid', function (): void {
    $productDeliveryOption = teacherCourseOption(
        $this->teacher,
        ['moodle_course_id' => 42],
        ['enrolled_count' => 12, 'capacity' => 20],
    );

    bindTeacherImsCourses([], ready: false);

    $response = getJson(route('api.v1.shop.teacher.courses.show', [
        'deliveryOption' => $productDeliveryOption->uuid,
    ]))->assertOk();

    $response->assertJsonPath('data.course.id', $productDeliveryOption->uuid)
        ->assertJsonPath('data.course.source', 'shop')
        ->assertJsonPath('data.course.students_count', 12)
        ->assertJsonPath('data.course.capacity', 20)
        ->assertJsonPath('data.course.capabilities.sso.enabled', true)
        ->assertJsonPath('data.course.capabilities.sso.provider', 'moodle')
        ->assertJsonPath('data.course.capabilities.grades.reason', 'not_linked_to_ims')
        ->assertJsonPath('data.description', $productDeliveryOption->product->short_description);
});

it('shows an IMS-only course by code', function (): void {
    bindTeacherImsCourses([imsTeacherCourse('IMS-9')]);

    $response = getJson(route('api.v1.shop.teacher.courses.show-by-code', ['courseCode' => 'IMS-9']))
        ->assertOk();

    $response->assertJsonPath('data.course.source', 'ims')
        ->assertJsonPath('data.course.product_delivery_option_uuid', null)
        ->assertJsonPath('data.course.capabilities.grades.enabled', true)
        ->assertJsonPath('data.course.capabilities.attendance.enabled', true)
        ->assertJsonPath('data.course.capabilities.sso.reason', 'no_sso_provider')
        ->assertJsonPath('data.description', null);
});

it('shows a course backed by both sources on either route', function (): void {
    $productDeliveryOption = teacherCourseOption($this->teacher, ['ims_course_code' => 'IMS-1']);

    bindTeacherImsCourses([imsTeacherCourse('IMS-1')]);

    getJson(route('api.v1.shop.teacher.courses.show-by-code', ['courseCode' => 'IMS-1']))
        ->assertOk()
        ->assertJsonPath('data.course.source', 'shop_ims')
        ->assertJsonPath('data.course.id', 'IMS-1')
        ->assertJsonPath('data.course.capabilities.grades.enabled', true)
        ->assertJsonPath('data.course.product_delivery_option_uuid', $productDeliveryOption->uuid);

    getJson(route('api.v1.shop.teacher.courses.show', [
        'deliveryOption' => $productDeliveryOption->uuid,
    ]))
        ->assertOk()
        ->assertJsonPath('data.course.source', 'shop_ims')
        ->assertJsonPath('data.course.id', 'IMS-1');
});

it('returns 404 for a course that belongs to no source', function (): void {
    bindTeacherImsCourses([]);

    getJson(route('api.v1.shop.teacher.courses.show-by-code', ['courseCode' => 'UNKNOWN-1']))
        ->assertNotFound();
});

it('returns 404 for another teachers delivery option', function (): void {
    $otherTeacher = Teacher::factory()->create();

    $foreignPdo = teacherCourseOption($otherTeacher);

    bindTeacherImsCourses([], ready: false);

    getJson(route('api.v1.shop.teacher.courses.show', ['deliveryOption' => $foreignPdo->uuid]))
        ->assertNotFound();
});

it('does not show a non-course delivery option', function (): void {
    $seminarProduct = Product::factory()->withSeminar()->create();

    $productDeliveryOption = ProductDeliveryOption::factory()
        ->for($seminarProduct)
        ->create([
            'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
            'details_json'     => [],
        ]);

    $productDeliveryOption->teachers()->attach($this->teacher);

    bindTeacherImsCourses([], ready: false);

    getJson(route('api.v1.shop.teacher.courses.show', ['deliveryOption' => $productDeliveryOption->uuid]))
        ->assertNotFound();
});

// ─── Authorization ─────────────────────────────────────────────────────────

it('returns 403 when the authenticated user has no teacher profile', function (): void {
    $nonTeacher = User::factory()->create();
    $this->customer($nonTeacher);

    getJson(route('api.v1.shop.teacher.courses.index'))->assertForbidden();
});

it('returns 401 when not authenticated', function (): void {
    $this->app->get('auth')->forgetGuards();

    getJson(route('api.v1.shop.teacher.courses.index'))->assertUnauthorized();
});
