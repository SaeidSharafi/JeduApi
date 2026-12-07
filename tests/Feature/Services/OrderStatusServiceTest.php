<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\EnrollmentStatusEnum;
use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Events\OrderStatusUpdatedEvent;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Bundle;
use App\Models\DiscountCoupon;
use App\Models\DiscountPromotion;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Services\OrderStatusService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

mutates(OrderStatusService::class);

describe('OrderStatusService', function (): void {

    beforeEach(function (): void {
        // Payment completion cascades through OrderStatusUpdateListener, which
        // dispatches ProvisionEnrollmentProviderJob. Those jobs hit real
        // integration services (disabled in tests); fake the queue so the
        // order-status cascade is tested in isolation, like CheckoutTest does.
        Queue::fake([
            ProvisionEnrollmentProviderJob::class,
        ]);
    });

    it('sets order status to PENDING when there is no item', function (): void {
        $order = Order::factory()->create(['status' => OrderStatusEnum::PROCESSING]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::PENDING);
    });

    it('sets order status to REFUNDED when all items are refunded', function (): void {
        $order = Order::factory()->create();
        OrderItem::factory()->count(2)->for($order)->create([
            'status' => OrderItemStatusEnum::REFUNDED,
        ]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::REFUNDED);
    });

    it('sets order status to PARTIALLY_REFUNDED when some items are refunded', function (): void {
        $order = Order::factory()->create();
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::REFUNDED]);
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::COMPLETED]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::PARTIALLY_REFUNDED);
    });

    it('sets order status to COMPLETED when all items are completed', function (): void {
        $order = Order::factory()->create();
        OrderItem::factory()->count(2)->for($order)->create([
            'status' => OrderItemStatusEnum::COMPLETED,
        ]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::COMPLETED);
    });

    it('sets order status to PROCESSING when items are in a mixed state', function (): void {
        $order = Order::factory()->create();
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::PENDING]);
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::COMPLETED]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::PROCESSING);
    });

    it('increments promotion and coupon usage counters when order transitions to COMPLETED', function (): void {
        $promotion = DiscountPromotion::factory()->create(['is_active' => true]);
        $coupon    = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'SAVE10',
        ]);

        $order = Order::factory()->create([
            'status'                      => OrderStatusEnum::PENDING,
            'applied_coupon_code'         => 'SAVE10',
            'applied_cart_discounts_json' => [
                [
                    'promotion_id'   => $promotion->id,
                    'promotion_name' => $promotion->name,
                    'applied_amount' => 5000,
                    'coupon_code'    => 'SAVE10',
                ],
            ],
        ]);
        OrderItem::factory()->count(2)->for($order)->create(['status' => OrderItemStatusEnum::COMPLETED]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::COMPLETED);
        expect($promotion->fresh()->total_usage_count)->toBe(1);
        expect($coupon->fresh()->usage_count)->toBe(1);
    });

    it('does not increment usage counters when order transitions to a non-completed status', function (): void {
        $promotion = DiscountPromotion::factory()->create(['is_active' => true]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'SAVE10',
        ]);

        $order = Order::factory()->create([
            'status'                      => OrderStatusEnum::PENDING,
            'applied_coupon_code'         => 'SAVE10',
            'applied_cart_discounts_json' => [
                [
                    'promotion_id'   => $promotion->id,
                    'promotion_name' => $promotion->name,
                    'applied_amount' => 5000,
                    'coupon_code'    => 'SAVE10',
                ],
            ],
        ]);
        // Mixed item state resolves to PROCESSING, not COMPLETED.
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::PENDING]);
        OrderItem::factory()->for($order)->create(['status' => OrderItemStatusEnum::COMPLETED]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        expect($order->fresh()->status)->toBe(OrderStatusEnum::PROCESSING);
        expect($promotion->fresh()->total_usage_count)->toBe(0);
    });

    it('does not increment usage counters again when order is already COMPLETED', function (): void {
        $promotion = DiscountPromotion::factory()->create(['is_active' => true]);
        $coupon    = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'SAVE10',
        ]);

        $order = Order::factory()->create([
            'status'                      => OrderStatusEnum::PENDING,
            'applied_coupon_code'         => 'SAVE10',
            'applied_cart_discounts_json' => [
                [
                    'promotion_id'   => $promotion->id,
                    'promotion_name' => $promotion->name,
                    'applied_amount' => 5000,
                    'coupon_code'    => 'SAVE10',
                ],
            ],
        ]);
        OrderItem::factory()->count(2)->for($order)->create(['status' => OrderItemStatusEnum::COMPLETED]);

        // First transition increments.
        app(OrderStatusService::class)->updateParentOrderStatus($order);

        // A second call (e.g. from a later payment) must not double-count.
        app(OrderStatusService::class)->updateParentOrderStatus($order->fresh());

        expect($order->fresh()->status)->toBe(OrderStatusEnum::COMPLETED);
        expect($promotion->fresh()->total_usage_count)->toBe(1);
        expect($coupon->fresh()->usage_count)->toBe(1);
    });

    it('sets order status to CANCELLED when items are CANCELLED', function (): void {
        $order = Order::factory()->create(['status' => OrderStatusEnum::PENDING]);
        OrderItem::factory()->count(2)->for($order)->create([
            'status' => OrderItemStatusEnum::CANCELLED,
        ]);

        app(OrderStatusService::class)->updateParentOrderStatus($order);

        $order->refresh();
        expect($order->status)->toBe(OrderStatusEnum::CANCELLED)
            ->and($order->cancelled_at)->not->toBeNull()
            ->and($order->cancelled_reason)->toBe(OrderCancellationReasonEnum::SYSTEM);
    });

    it('updates enrollment to ACTIVE when item becomes COMPLETED', function (): void {
        $item       = OrderItem::factory()->create(['status' => OrderItemStatusEnum::COMPLETED]);
        $enrollment = Enrollment::factory()->for($item)->create([
            'enrollment_status' => EnrollmentStatusEnum::AWAITING_PAYMENT,
        ]);

        app(OrderStatusService::class)->updateEnrollmentStatus($item);

        $enrollment->refresh();
        expect($enrollment->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
            ->and($enrollment->access_start_date)->not->toBeNull();
    });

    it('updates enrollment to CANCELLED when item becomes REFUNDED', function (): void {
        $item       = OrderItem::factory()->create(['status' => OrderItemStatusEnum::REFUNDED]);
        $enrollment = Enrollment::factory()->for($item)->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        ]);

        app(OrderStatusService::class)->updateEnrollmentStatus($item);

        expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::CANCELLED);
    });

    it('does not change enrollment status when item is PENDING', function (): void {
        $item       = OrderItem::factory()->create(['status' => OrderItemStatusEnum::PENDING]);
        $enrollment = Enrollment::factory()->for($item)->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        ]);

        app(OrderStatusService::class)->updateEnrollmentStatus($item);

        expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
    });

    it('creates enrollment after payment success', function (): void {
        $items = [
            [
                'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
                'status'       => OrderItemStatusEnum::PENDING,
                'price'        => 100000,
                'total'        => 100000,
            ],
        ];

        $order = Order::factory()
            ->withCalculatedTotals($items)
            ->create(['status' => OrderStatusEnum::PENDING]);

        $order->refresh();
        $item = $order->items->first();

        Payment::factory()->create([
            'order_id' => $order->id,
            'status'   => PaymentStatusEnum::COMPLETED,
            'amount'   => 100000,
        ]);

        expect(Enrollment::where('order_item_id', $item->id)->exists())->toBeFalse();

        app(OrderStatusService::class)->handlePaymentCompletion($order);

        expect(Enrollment::where('order_item_id', $item->id)->exists())->toBeTrue();
    });

    it('correctly cascades all status changes after a payment', function (): void {
        $order = Order::factory()->create(['status' => OrderStatusEnum::PENDING]);

        $item1 = OrderItem::factory()->for($order)->create([
            'status'       => OrderItemStatusEnum::PENDING,
            'payment_type' => OrderItemPaymentTypeEnum::PRE_PAYMENT,
        ]);
        Enrollment::factory()->for($item1)->create(['enrollment_status' => EnrollmentStatusEnum::AWAITING_PAYMENT]);

        $item2 = OrderItem::factory()->for($order)->create([
            'status'       => OrderItemStatusEnum::PENDING,
            'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
        ]);
        Enrollment::factory()->for($item2)->create(['enrollment_status' => EnrollmentStatusEnum::AWAITING_PAYMENT]);

        app(OrderStatusService::class)->handlePaymentCompletion($order->fresh());

        $this->assertDatabaseHas('order_items', [
            'id'     => $item1->id,
            'status' => OrderItemStatusEnum::COMPLETED->value,
        ]);
        $this->assertDatabaseHas('order_items', [
            'id'     => $item2->id,
            'status' => OrderItemStatusEnum::COMPLETED->value,
        ]);

        expect($item1->enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
        expect($item2->enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);

        $this->assertDatabaseHas('orders', [
            'id'     => $order->id,
            'status' => OrderStatusEnum::COMPLETED->value,
        ]);
    });

    it('dispatches provisioning when payment completes an already completed admin order', function (): void {
        Event::fake([OrderStatusUpdatedEvent::class]);

        $deliveryOption = ProductDeliveryOption::factory()->create([
            'details_json' => ['ims_course_code' => 'IMS-ADMIN-ORDER'],
        ]);
        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);
        $item  = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => $deliveryOption->id,
            'status'                     => OrderItemStatusEnum::PENDING,
        ]);

        app(OrderStatusService::class)->handlePaymentCompletion($order->fresh());

        Event::assertDispatched(OrderStatusUpdatedEvent::class, function (OrderStatusUpdatedEvent $event) use ($order): bool {
            return $event->order->is($order);
        });
        $this->assertDatabaseHas('order_items', [
            'id'     => $item->id,
            'status' => OrderItemStatusEnum::COMPLETED->value,
        ]);
    });

    it('sets order to PROCESSING when FULL_PAYMENT trigger but order has balance_due > 0', function (): void {
        $original = config('order.provisioning.trigger');
        config(['order.provisioning.trigger' => 'full_payment']);

        $order = Order::factory()->create([
            'status'      => OrderStatusEnum::PENDING,
            'grand_total' => 10000,
        ]);
        $item = OrderItem::factory()->for($order)->create([
            'status' => OrderItemStatusEnum::PENDING,
        ]);

        Enrollment::factory()->for($item)->create();

        app(OrderStatusService::class)->handlePaymentCompletion($order->fresh());

        $this->assertDatabaseHas('orders', [
            'id'     => $order->id,
            'status' => OrderStatusEnum::PROCESSING->value,
        ]);
        $this->assertDatabaseHas('order_items', [
            'id'     => $item->id,
            'status' => OrderItemStatusEnum::PENDING->value, // NOT completed
        ]);

        config(['order.provisioning.trigger' => $original]);
    });

    it('provisions a prepayment order once its deposit lands under the FULL_PAYMENT trigger', function (): void {
        $original = config('order.provisioning.trigger');
        config(['order.provisioning.trigger' => 'full_payment']);

        try {
            $deliveryOption = ProductDeliveryOption::factory()->create([
                'details_json' => ['ims_course_code' => 'IMS-DEPOSIT-ORDER'],
            ]);

            // A deposit line bills its `total` (the deposit); the remaining
            // course value stays in `prepayment_remainder` and is settled
            // outside the e-shop, so the deposit is the whole bill.
            $order = Order::factory()
                ->withCalculatedTotals([[
                    'product_delivery_option_id' => $deliveryOption->id,
                    'payment_type'               => OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    'price'                      => 100000,
                    'total'                      => 10000,
                ]])
                ->create(['status' => OrderStatusEnum::PENDING]);

            $item = $order->fresh()->items->sole();

            Payment::factory()->create([
                'order_id' => $order->id,
                'status'   => PaymentStatusEnum::COMPLETED,
                'amount'   => 10000,
            ]);

            expect($order->fresh()->grand_total)->toBe(10000)
                ->and($order->fresh()->prepayment_remainder)->toBe(90000)
                ->and($order->fresh()->balance_due)->toBe(0);

            app(OrderStatusService::class)->handlePaymentCompletion($order->fresh());

            $this->assertDatabaseHas('orders', [
                'id'     => $order->id,
                'status' => OrderStatusEnum::COMPLETED->value,
            ]);
            $this->assertDatabaseHas('order_items', [
                'id'     => $item->id,
                'status' => OrderItemStatusEnum::COMPLETED->value,
            ]);

            $enrollment = Enrollment::where('order_item_id', $item->id)->sole();

            expect($enrollment->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
                ->and($enrollment->access_start_date)->not->toBeNull();

            // The next stage consumes COMPLETED: a provisioning job must be on
            // the queue for the provider plan resolved from the delivery option.
            Queue::assertPushed(ProvisionEnrollmentProviderJob::class);
        } finally {
            config(['order.provisioning.trigger' => $original]);
        }
    });

    it('sets order to PROCESSING and does not complete items when provisioning trigger is MANUAL_APPROVAL',
        function (): void {
            config()->set('order.provisioning.trigger', 'manual_approval');

            $order = Order::factory()->create(['status' => OrderStatusEnum::PENDING]);
            $item  = OrderItem::factory()->for($order)->create([
                'status' => OrderItemStatusEnum::PENDING,
            ]);
            Enrollment::factory()->for($item)->create();

            app(OrderStatusService::class)->handlePaymentCompletion($order->fresh());

            $this->assertDatabaseHas('orders', [
                'id'     => $order->id,
                'status' => OrderStatusEnum::PROCESSING->value,
            ]);
            $this->assertDatabaseHas('order_items', [
                'id'     => $item->id,
                'status' => OrderItemStatusEnum::PENDING->value,
            ]);

            config()->set('order.provisioning.trigger', 'any_payment');
        });

    it('rejects a structural Bundle line reaching payment completion with a domain invariant error', function (): void {
        $bundle  = Bundle::factory()->create();
        $product = Product::factory()->create([
            'productable_type' => ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $bundleOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => FulfillmentTypeEnum::COMPOSITE,
            'delivery_method'  => DeliveryMethodEnum::BUNDLE,
            'details_json'     => [],
        ]);

        $order = Order::factory()->create(['status' => OrderStatusEnum::PENDING]);
        $item  = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => $bundleOption->id,
            'status'                     => OrderItemStatusEnum::PENDING,
        ]);

        // A parent Bundle PDO never becomes a standalone Order Item (checkout
        // expands it into component items only). If one ever reaches payment
        // completion the invariant guard must fail loudly instead of silently
        // skipping or materializing a structural Enrollment.
        expect(fn () => app(OrderStatusService::class)->handlePaymentCompletion($order->fresh()))
            ->toThrow(\App\Exceptions\BundleStructuralInvariantException::class);

        $this->assertDatabaseMissing('enrollments', [
            'order_item_id'              => $item->id,
            'product_delivery_option_id' => $bundleOption->id,
        ]);
    });
});
