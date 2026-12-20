<?php

declare(strict_types=1);

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Exceptions\InvalidEnrollmentCourseSourceException;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Services\Enrollment\EnrollmentManagementPolicy;

mutates(EnrollmentManagementPolicy::class);

it('supports managed provisioning only for a catalog-backed enrollment', function (): void {
    $liveItem = new OrderItem(['product_data_snapshot_json' => []]);
    $live     = new Enrollment(['product_delivery_option_id' => 7]);
    $live->setRelation('orderItem', $liveItem);

    $savedItem = new OrderItem(['product_data_snapshot_json' => ['historical_course' => [
        'name'             => 'Saved Course',
        'uuid'             => 'saved-policy-uuid',
        'price'            => 1000,
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value,
        'details_json'     => [],
    ]]]);
    $saved = new Enrollment(['product_delivery_option_id' => null]);
    $saved->setRelation('orderItem', $savedItem);

    $policy = app(EnrollmentManagementPolicy::class);

    expect($policy->supportsManagedProvisioning($live))->toBeTrue()
        ->and($policy->supportsManagedProvisioning($saved))->toBeFalse();
});

it('rejects an enrollment without a valid course source', function (): void {
    $enrollment = new Enrollment(['product_delivery_option_id' => null]);
    $enrollment->setRelation('orderItem', new OrderItem(['product_data_snapshot_json' => []]));

    expect(fn () => app(EnrollmentManagementPolicy::class)->supportsManagedProvisioning($enrollment))
        ->toThrow(InvalidEnrollmentCourseSourceException::class);
});
