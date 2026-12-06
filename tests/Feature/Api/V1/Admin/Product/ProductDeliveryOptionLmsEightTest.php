<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    $this->product  = Product::factory()->create();
    $this->teachers = Teacher::factory()->count(2)->create();

    $this->payload = [
        'name'                    => 'LMS Eight Course',
        'price'                   => 1_000_000,
        'status'                  => 'draft',
        'is_prepayment_available' => false,
        'is_featured'             => false,
        'teachers'                => $this->teachers->pluck('id')->all(),
        'details'                 => ['lms_course_id' => 88],
    ];
});

it('creates an lms_eight delivery option under either fulfillment type', function (string $fulfillmentType): void {
    $this->authorized_user([PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE->value]);

    $response = $this->postJson(
        route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
        array_merge($this->payload, [
            'fulfillment_type' => $fulfillmentType,
            'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT->value,
        ]),
    );

    $response->assertCreated()
        ->assertJsonPath('data.fulfillment_type.value', $fulfillmentType)
        ->assertJsonPath('data.delivery_method.value', DeliveryMethodEnum::LMS_EIGHT->value)
        ->assertJsonPath('data.details.lms_course_id', 88);

    $deliveryOption = ProductDeliveryOption::query()->latest('id')->firstOrFail();

    expect($deliveryOption->fulfillment_type->value)->toBe($fulfillmentType)
        ->and($deliveryOption->delivery_method)->toBe(DeliveryMethodEnum::LMS_EIGHT)
        ->and($deliveryOption->details_json['lms_course_id'])->toBe(88);
})->with([
    'online fulfillment'  => [FulfillmentTypeEnum::ONLINE_SERVICE->value],
    'offline fulfillment' => [FulfillmentTypeEnum::OFFLINE_SERVICE->value],
]);

it('accepts a course slug for an lms_eight delivery option', function (): void {
    $this->authorized_user([PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE->value]);

    $this->postJson(
        route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
        array_merge($this->payload, [
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value,
            'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT->value,
            'details'          => ['lms_course_id' => 'test-provisioning'],
        ]),
    )
        ->assertCreated()
        ->assertJsonPath('data.details.lms_course_id', 'test-provisioning');

    expect(ProductDeliveryOption::query()->latest('id')->firstOrFail()->details_json['lms_course_id'])
        ->toBe('test-provisioning');
});

it('requires the lms course id for an lms_eight delivery option', function (): void {
    $this->authorized_user([PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE->value]);

    $this->postJson(
        route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
        array_merge($this->payload, [
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value,
            'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT->value,
            'details'          => [],
        ]),
    )->assertUnprocessable()
        ->assertJsonValidationErrors('details.lms_course_id');
});
