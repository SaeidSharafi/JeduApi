<?php

declare(strict_types=1);

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Exceptions\InvalidEnrollmentCourseSourceException;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\EnrollmentCourseResolver;

mutates(EnrollmentCourseResolver::class);

function savedCourseSnapshot(array $overrides = []): array
{
    return array_replace([
        'name'             => 'Saved Course',
        'short_name'       => 'Saved',
        'uuid'             => 'saved-course-uuid',
        'price'            => 2500,
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value,
        'details_json'     => ['ims_course_code' => 'SAVED-1'],
    ], $overrides);
}

function courseEnrollmentForResolver(?ProductDeliveryOption $option, array $snapshot): Enrollment
{
    $item = new OrderItem([
        'product_delivery_option_id' => $option?->id,
        'product_data_snapshot_json' => ['historical_course' => $snapshot],
    ]);
    $enrollment = new Enrollment([
        'product_delivery_option_id' => $option?->id,
        'order_item_id'              => 1,
    ]);
    $enrollment->setRelation('orderItem', $item);
    $enrollment->setRelation('productDeliveryOption', $option);

    return $enrollment;
}

it('resolves course facts from a live delivery option', function (): void {
    $product = new Product([
        'name'             => 'Live Course',
        'short_name'       => 'Live',
        'productable_type' => 'course',
    ]);
    $product->setRelation('productable', new Course(['full_name' => 'Live Course']));
    $option = (new ProductDeliveryOption())->forceFill([
        'uuid'             => 'live-option-uuid',
        'name'             => 'Online',
        'price'            => 9000,
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
    ]);
    $option->setRelation('product', $product);
    $enrollment = new Enrollment(['product_delivery_option_id' => 7]);
    $enrollment->setRelation('productDeliveryOption', $option);
    $item = new OrderItem(['name' => 'Purchase title', 'product_data_snapshot_json' => []]);
    $enrollment->setRelation('orderItem', $item);

    $course = app(EnrollmentCourseResolver::class)->resolve($enrollment);

    expect($course->isCatalogBacked())->toBeTrue()
        ->and($course->productName())->toBe('Live Course')
        ->and($course->courseUuid())->toBe('live-option-uuid')
        ->and($course->price())->toBe(9000)
        ->and($course->deliveryMethod())->toBe(DeliveryMethodEnum::LMS_MOODLE);
});

it('resolves saved purchase facts without a live delivery option', function (): void {
    $enrollment = courseEnrollmentForResolver(null, savedCourseSnapshot());

    $course = app(EnrollmentCourseResolver::class)->resolve($enrollment);

    expect($course->isCatalogBacked())->toBeFalse()
        ->and($course->productName())->toBe('Saved Course')
        ->and($course->productSlug())->toBe('saved-course-uuid')
        ->and($course->price())->toBe(2500)
        ->and($course->deliveryMethod())->toBe(DeliveryMethodEnum::LMS_MOODLE)
        ->and($course->imsCourseCode())->toBe('SAVED-1');
});

it('rejects an enrollment with both or neither course source', function (bool $hasDeliveryOption, bool $hasSnapshot): void {
    $option = $hasDeliveryOption
        ? (new ProductDeliveryOption())->forceFill([
            'uuid'             => 'both-live-option',
            'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
        ])
        : null;
    $item = new OrderItem([
        'product_data_snapshot_json' => $hasSnapshot
            ? ['historical_course' => savedCourseSnapshot()]
            : [],
    ]);
    $enrollment = new Enrollment([
        'product_delivery_option_id' => $hasDeliveryOption ? 7 : null,
    ]);
    $enrollment->setRelation('productDeliveryOption', $option);
    $enrollment->setRelation('orderItem', $item);

    expect(fn () => app(EnrollmentCourseResolver::class)->resolve($enrollment))
        ->toThrow(InvalidEnrollmentCourseSourceException::class);
})->with([
    'neither source' => [false, false],
    'both sources'   => [true, true],
]);
