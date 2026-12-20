<?php

declare(strict_types=1);

use App\Enums\EnrollmentStatusEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Tests\Support\Traits\AuthTestTrait;

uses(AuthTestTrait::class);

it('serializes historical enrollment and order items without a live delivery option', function (): void {
    $this->authorized_user([
        PermissionEnum::ENROLLMENT_VIEW_ANY->value,
        PermissionEnum::ENROLLMENT_VIEW->value,
        PermissionEnum::ORDER_VIEW->value,
    ]);
    $customer = User::factory()->create();
    $snapshot = [
        'name'              => 'Legacy Admin Course',
        'short_name'        => 'Legacy Admin',
        'delivery_method'   => 'lms_moodle',
        'fulfillment_type'  => 'online_service',
        'price'             => 5300,
        'details_json'      => ['ims_course_code' => 'ADMIN-IMS-53'],
        'legacy_product_id' => 53,
        'uuid'              => 'legacy-admin-course-53',
    ];
    $order = Order::factory()->create([
        'customer_id'            => $customer->id,
        'customer_email'         => $customer->email,
        'customer_phone'         => $customer->phone,
        'customer_first_name'    => $customer->first_name,
        'customer_last_name'     => $customer->last_name,
        'customer_snapshot_json' => $customer->toArray(),
    ]);
    $item = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'vendor_id'                  => null,
        'product_delivery_option_id' => null,
        'name'                       => $snapshot['name'],
        'sku'                        => 'legacy-admin-53',
        'price'                      => $snapshot['price'],
        'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT,
        'status'                     => OrderItemStatusEnum::COMPLETED,
        'product_data_snapshot_json' => ['historical_course' => $snapshot],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $customer->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
    ]);

    $this->getJson(route('api.v1.admin.enrollments.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.productDeliveryOption', null)
        ->assertJsonPath('data.data.0.product_identity.product_name', 'Legacy Admin Course')
        ->assertJsonPath('data.data.0.product_identity.productable_type.value', 'course');

    $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $enrollment->id]))
        ->assertOk()
        ->assertJsonPath('data.productDeliveryOption', null)
        ->assertJsonPath('data.orderItem.product_delivery_option_id', null)
        ->assertJsonPath('data.orderItem.vendor', null)
        ->assertJsonPath('data.orderItem.product_identity.product_name', 'Legacy Admin Course');

    $this->getJson(route('api.v1.admin.orders.show', ['order' => $order->id]))
        ->assertOk()
        ->assertJsonPath('data.items.0.product_delivery_option_id', null)
        ->assertJsonPath('data.items.0.vendor', null)
        ->assertJsonPath('data.items.0.product_identity.product_name', 'Legacy Admin Course')
        ->assertJsonPath('data.items.0.product_identity.productable_type.value', 'course');
});
