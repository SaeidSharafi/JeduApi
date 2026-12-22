<?php

declare(strict_types=1);

use App\Actions\Shop\Student\ListStudentEnrollmentsAction;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Http\Controllers\Api\Shop\Student\CourseController;
use App\Models\Category;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\User;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(ListStudentEnrollmentsAction::class, CourseController::class);

beforeEach(function (): void {
    $this->customer();
});

it('lists only course enrollments', function (): void {
    $courseEnrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);
    createEnrollment($this->user, DeliveryMethodEnum::LIVE_SESSION_NILIROOM, productableType: ProductableEnum::SEMINAR);
    createEnrollment($this->user, DeliveryMethodEnum::DIRECT_DOWNLOAD, productableType: ProductableEnum::DIGITAL_ASSET);

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.uuid', $courseEnrollment->uuid);
});

it('lists the duration-based end and derived expiry without waiting for the sweep', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 6)->setTime(12, 0));
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);
    $enrollment->productDeliveryOption->update(['access_days' => 3]);
    $enrollment->update([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-12-01',
        'access_end_date'   => null,
    ]);

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonPath('data.data.0.enrollment_status.value', 'expired')
        ->assertJsonPath('data.data.0.access_end_date', fn (string $date): bool => str_starts_with($date, '1405-09-13 '));
    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and($enrollment->fresh()->access_end_date)->toBeNull();
});

it('redacts stored Moodle grades from course enrollment lists while survey results are locked', function (): void {
    $deliveryOption = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'survey_required'  => true,
        'product_id'       => Product::factory()->withCourse(),
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->forceFill(['provisioning_data' => ['providers' => [
        'moodle'      => ['sync' => ['course_grade' => 'A', 'activities' => [['score' => '95', 'grade' => '95']]]],
        'moodle_quiz' => ['sync' => ['course_grade' => 'B', 'activities' => [['score' => '80', 'grade' => '80']]]],
    ]]])->saveQuietly();

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle.sync.course_grade', null)
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle.sync.activities.0.score', null)
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle.sync.activities.0.grade', null)
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle_quiz.sync.course_grade', null)
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle_quiz.sync.activities.0.score', null)
        ->assertJsonPath('data.data.0.provisioning_data.providers.moodle_quiz.sync.activities.0.grade', null);
});

it('should filter by fulfillment type', function (): void {
    createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON, 2);
    createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE);
    $this->getJson(route('api.v1.shop.student.courses.index', [
        'filter' => ['fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value],
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.product.fulfillment_type.value',
            FulfillmentTypeEnum::ONLINE_SERVICE->value);
});

it('should filter by product name', function (): void {
    $product = Product::factory()->withCourse()->create([
        'name' => 'Test Product',
    ]);
    $deliveryOption = ProductDeliveryOption::factory()
        ->create([
            'name'            => 'Test Product',
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE->value,
            'product_id'      => $product->id,
        ]);
    createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, 5);
    createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $this->getJson(route('api.v1.shop.student.courses.index', [
        'filter' => ['name' => 'Test Product'],
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.product.name', 'Test Product');
});

it('should paginate results', function (): void {
    createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, count: 5);
    $this->getJson(route('api.v1.shop.student.courses.index', [
        'per_page' => 1,
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.total', 5);
});

it('filters by enrolled school slug and returns distinct own categories independent of pagination', function (): void {
    $school             = Category::factory()->create(['name' => 'North School', 'slug' => 'north-school']);
    $secondSchool       = Category::factory()->create(['name' => 'South School', 'slug' => 'south-school']);
    $otherStudentSchool = Category::factory()->create(['name' => 'Other School', 'slug' => 'other-school']);

    $createCategorizedEnrollment = function (User $user, Category $category): void {
        $product = Product::factory()->withCourse()->create();
        $product->categories()->attach($category->id);
        $option = ProductDeliveryOption::factory()->create([
            'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
            'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
            'product_id'       => $product->id,
        ]);

        createEnrollment($user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $option);
    };

    $createCategorizedEnrollment($this->user, $school);
    $createCategorizedEnrollment($this->user, $school);
    $createCategorizedEnrollment($this->user, $secondSchool);
    $createCategorizedEnrollment(User::factory()->create(), $otherStudentSchool);

    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'customer_email'         => $this->user->email,
        'customer_phone'         => $this->user->phone,
        'customer_first_name'    => $this->user->first_name,
        'customer_last_name'     => $this->user->last_name,
        'customer_snapshot_json' => $this->user->toArray(),
    ]);
    $orderItem = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => 'Historical Course',
        'sku'                        => 'historical-course',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'             => 'Historical Course',
            'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value,
        ]],
    ]);
    Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $orderItem->id,
        'customer_id'                => $this->user->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
    ]);

    $this->getJson(route('api.v1.shop.student.courses.index', [
        'filter'   => ['category' => $school->slug],
        'per_page' => 1,
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('metadata.categories', [
            ['name' => $school->name, 'slug' => $school->slug],
            ['name' => $secondSchool->name, 'slug' => $secondSchool->slug],
        ]);
});

it('returns the first root product category in course list and detail and null when uncategorized', function (): void {
    $root  = Category::factory()->create(['name' => 'Root School', 'slug' => 'root-school']);
    $child = Category::factory()->create([
        'name'      => 'Child School',
        'slug'      => 'child-school',
        'parent_id' => $root->id,
    ]);
    $product = Product::factory()->withCourse()->create();
    $product->categories()->attach([$root->id, $child->id]);
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => $product->id,
    ]);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $option);

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonPath('data.data.0.product.category', ['name' => $root->name, 'slug' => $root->slug]);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.product.category', ['name' => $root->name, 'slug' => $root->slug]);

    $uncategorizedProduct = Product::factory()->withCourse()->create();
    $uncategorizedOption  = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
        'product_id'       => $uncategorizedProduct->id,
    ]);
    $uncategorizedEnrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $uncategorizedOption);

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonPath('data.data', fn (array $items): bool => collect($items)
            ->firstWhere('uuid', $uncategorizedEnrollment->uuid)['product']['category'] === null);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $uncategorizedEnrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.product.category', null);
});

it('shows current user specific enrollment details', function (): void {
    $product = Product::factory()->withCourse()->create([
        'name' => 'Test Product',
    ]);
    $deliveryOption = ProductDeliveryOption::factory()
        ->create([
            'name'            => 'Test Product',
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE->value,
            'product_id'      => $product->id,
        ]);
    createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, 5);
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LMS_MOODLE, deliveryOption: $deliveryOption);
    $enrollment->update([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => now()->subDay()->toDateString(),
        'access_end_date'   => now()->addDay()->toDateString(),
    ]);
    $response = $this->getJson(route('api.v1.shop.student.courses.show', [
        'enrollment' => $enrollment->uuid,
        'per_page'   => 1,
    ]));

    $response->assertOk();
    $response->assertJson(function (Illuminate\Testing\Fluent\AssertableJson $json) use ($enrollment): void {
        $enrollment->load('product');
        $json->where('data.uuid', $enrollment->uuid)
            ->where('data.enrollment_status', [
                'value' => $enrollment->enrollment_status->value,
                'label' => $enrollment->enrollment_status->translate(),
            ])
            ->where('data.product.name', $enrollment->product->name)
            ->etc();
    });

});

it('returns 404 when showing a seminar enrollment on the courses route', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::LIVE_SESSION_NILIROOM, productableType: ProductableEnum::SEMINAR);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $enrollment->uuid]))
        ->assertNotFound()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_found')]);
});

it('does not show other users enrollment details', function (): void {
    $user       = User::factory()->create()->fresh();
    $enrollment = createEnrollment($user, DeliveryMethodEnum::LMS_MOODLE);

    $this->getJson(route('api.v1.shop.student.courses.show', [
        'enrollment' => $enrollment->uuid,
        'per_page'   => 1,
    ]))
        ->assertNotFound()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_found')]);
});
