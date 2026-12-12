<?php

declare(strict_types=1);

use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Order\RefundStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Tests\Support\Traits\AuthTestTrait;

mutates(App\Data\Admin\Order\OrderData::class);
mutates(App\Data\Admin\Order\OrderItemData::class);

uses(AuthTestTrait::class);

describe('OrderController', function (): void {
    // 1. Index filters and sorts
    it('can filter and sort orders', function (): void {
        $this->authorized_user([PermissionEnum::ORDER_VIEW_ANY->value]);

        $customer = User::factory()->create();

        // Create a fully paid order
        Order::factory()->create([
            'customer_id'         => $customer->id,
            'status'              => OrderStatusEnum::COMPLETED->value,
            'increment_id'        => 1001,
            'customer_first_name' => 'John',
            'customer_email'      => 'john@example.com',
        ]);

        // Create a partially paid order
        $partialOrder = Order::factory()->create([
            'customer_id' => $customer->id,
            'status'      => OrderStatusEnum::PROCESSING->value,
        ]);

        $product = ProductDeliveryOption::factory()->create(['name' => 'Widget', 'sku' => 'SKU123']);
        $partialOrder->items()->create([
            'product_delivery_option_id' => $product->id,
            'qty_ordered'                => 1,
            'name'                       => 'Widget',
            'sku'                        => 'SKU123',
            'vendor_id'                  => App\Models\Vendor::factory()->create()->id,
            'product_data_snapshot_json' => [],
            'price'                      => 1000, 'total' => 1000, 'discount_amount' => 0, 'tax_amount' => 0,
            'payment_type'               => OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
        ]);
        $partialOrder->payments()->create([
            'amount'      => 20000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::FAILED->value,
            'admin_notes' => 'payment failed',
            'created_by'  => null,
            'customer_id' => $customer->id,
        ]);
        // Filter by status
        $this->getJson(route('api.v1.admin.orders.index',
            ['filter[payment_attempt_status]' => PaymentStatusEnum::FAILED->value]))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.payments.0.status.value', PaymentStatusEnum::FAILED->value);

        $this->getJson(route('api.v1.admin.orders.index', ['filter[status]' => OrderStatusEnum::COMPLETED->value]))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.status.value', OrderStatusEnum::COMPLETED->value);

        // Filter by increment_id
        $this->getJson(route('api.v1.admin.orders.index', ['filter[increment_id]' => '1001']))
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.increment_id', '1001');

        // Filter by product_name (partial)
        $this->getJson(route('api.v1.admin.orders.index', ['filter[product_name]' => 'Wid']))
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.items.0.name', 'Widget');

        // Filter by product_sku (partial)
        $this->getJson(route('api.v1.admin.orders.index', ['filter[product_sku]' => 'SKU']))
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.items.0.sku', 'SKU123');
    });

    it('filters orders by the computed payment status', function (OrderPaymentStatusEnum $status, array $expectedIncrementIds): void {
        $this->authorized_user([PermissionEnum::ORDER_VIEW_ANY->value]);

        $recordCompletedPayment = function (Order $order, int $amount): void {
            $order->payments()->create([
                'amount'      => $amount,
                'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
                'status'      => PaymentStatusEnum::COMPLETED->value,
                'admin_notes' => null,
                'created_by'  => null,
                'customer_id' => $order->customer_id,
            ]);
        };

        // Closed without money: cancelled.
        Order::factory()->create([
            'status'       => OrderStatusEnum::CANCELLED->value,
            'grand_total'  => 1000,
            'increment_id' => '2001',
        ]);

        // Open without money: pending.
        Order::factory()->create([
            'status'       => OrderStatusEnum::PENDING->value,
            'grand_total'  => 1000,
            'increment_id' => '2002',
        ]);

        $partiallyPaid = Order::factory()->create([
            'status'       => OrderStatusEnum::PROCESSING->value,
            'grand_total'  => 1000,
            'increment_id' => '2003',
        ]);
        $recordCompletedPayment($partiallyPaid, 400);

        $paid = Order::factory()->create([
            'status'       => OrderStatusEnum::PROCESSING->value,
            'grand_total'  => 1000,
            'increment_id' => '2004',
        ]);
        $recordCompletedPayment($paid, 1000);

        $partiallyRefunded = Order::factory()->create([
            'status'         => OrderStatusEnum::PROCESSING->value,
            'grand_total'    => 1000,
            'total_refunded' => 400,
            'increment_id'   => '2005',
        ]);
        $recordCompletedPayment($partiallyRefunded, 1000);

        $refunded = Order::factory()->create([
            'status'         => OrderStatusEnum::REFUNDED->value,
            'grand_total'    => 1000,
            'total_refunded' => 1000,
            'increment_id'   => '2006',
        ]);
        $recordCompletedPayment($refunded, 1000);

        // Every line refunded with a retained deduction: returned money is
        // below the received money, but the refund is complete.
        $refundedWithDeduction = Order::factory()->create([
            'status'         => OrderStatusEnum::REFUNDED->value,
            'grand_total'    => 1000,
            'total_refunded' => 600,
            'increment_id'   => '2008',
        ]);
        $recordCompletedPayment($refundedWithDeduction, 1000);

        // Completed without money is a settled comp order, so it is paid too.
        Order::factory()->create([
            'status'       => OrderStatusEnum::COMPLETED->value,
            'grand_total'  => 1000,
            'increment_id' => '2007',
        ]);

        $response = $this->getJson(route('api.v1.admin.orders.index', [
            'filter[payment_status]' => $status->value,
        ]));

        $response->assertOk()
            ->assertJsonPath('data.data.0.payment_status.value', $status->value);

        expect(collect($response->json('data.data'))->pluck('increment_id')->sort()->values()->all())
            ->toBe($expectedIncrementIds);
    })->with([
        'cancelled'          => [OrderPaymentStatusEnum::CANCELLED, ['2001']],
        'pending'            => [OrderPaymentStatusEnum::PENDING, ['2002']],
        'partially paid'     => [OrderPaymentStatusEnum::PARTIALLY_PAID, ['2003']],
        'paid'               => [OrderPaymentStatusEnum::PAID, ['2004', '2007']],
        'partially refunded' => [OrderPaymentStatusEnum::PARTIALLY_REFUNDED, ['2005']],
        'refunded'           => [OrderPaymentStatusEnum::REFUNDED, ['2006', '2008']],
    ]);

    it('returns no orders for an unknown computed payment status', function (): void {
        $this->authorized_user([PermissionEnum::ORDER_VIEW_ANY->value]);
        Order::factory()->create(['status' => OrderStatusEnum::PENDING->value, 'grand_total' => 1000]);

        $this->getJson(route('api.v1.admin.orders.index', ['filter[payment_status]' => 'not_a_status']))
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    });

    // 2. CRUD and permissions
    describe('CRUD operations with permissions', function (): void {
        beforeEach(function (): void {
            $this->product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        }
        );
        it('can create an order with permissions (full payment option)', function (): void {
            $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
            $user = User::factory()->create();

            $product = ProductDeliveryOption::factory()->create([
                'product_id' => $this->product->id,
                'status'     => PublicationStatusEnum::PUBLISHED,
                'price'      => 50000,
            ]);

            $orderData = [
                'status'      => OrderStatusEnum::PENDING->value,
                'customer_id' => $user->id,
                'items'       => [
                    [
                        'product_delivery_option_id' => $product->id,
                        'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value, // Pay in full
                        'discount_amount'            => 0,
                        'qty_ordered'                => 1,
                        'tax_amount'                 => 0,
                    ],
                ],
                'admin_notes' => 'Test order creation',
            ];

            $response = $this->postJson(route('api.v1.admin.orders.store'), $orderData);

            $response->assertStatus(201)
                ->assertJsonStructure([
                    'message',
                    'data' => [
                        'id', 'increment_id', 'status', 'payment_status', 'customer_id',
                        'total_item_count', 'total_qty_ordered', 'grand_total', 'total_paid',
                        'total_refunded', 'balance_due', 'items',
                    ],
                ])
                ->assertJsonPath('data.grand_total', 50000)
                ->assertJsonPath('data.total_refunded', 0)
                ->assertJsonPath('data.total_item_count', 1)
                ->assertJsonPath('data.total_qty_ordered', 1);

            $this->assertDatabaseHas('orders', [
                'customer_id' => $user->id,
                'status'      => OrderStatusEnum::PENDING->value,
                'grand_total' => 50000,
            ]);

            $this->assertDatabaseHas('order_items', [
                'order_id'                   => $response->json('data.id'),
                'product_delivery_option_id' => $product->id,
                'qty_ordered'                => 1,
                'price'                      => 50000,
                'total'                      => 50000,
                'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
            ]);

            $this->assertDatabaseEmpty('enrollments');

        });

        it('can create a partially paid order with permissions', function (): void {
            $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
            $user    = User::factory()->create();
            $product = ProductDeliveryOption::factory()->create([
                'product_id'              => $this->product->id,
                'status'                  => PublicationStatusEnum::PUBLISHED,
                'price'                   => 100000,
                'prepayment_amount'       => 20000,
                'is_prepayment_available' => true,
            ]);

            $orderData = [
                'status'      => OrderStatusEnum::PROCESSING->value,
                'customer_id' => $user->id,
                'items'       => [
                    [
                        'product_delivery_option_id' => $product->id,
                        'payment_type'               => OrderItemPaymentTypeEnum::PRE_PAYMENT->value, // Pay deposit
                        'discount_amount'            => 0, 'qty_ordered' => 1,
                        'tax_amount'                 => 0,
                    ],
                ],
            ];

            $response = $this->postJson(route('api.v1.admin.orders.store'), $orderData);

            $response->assertStatus(201)
                ->assertJsonPath('data.grand_total', 20000)
                ->assertJsonPath('data.balance_due', 20000)
                ->assertJsonPath('data.prepayment_remainder', 80000);
        });

        it('returns OrderData computed fields correctly for pre-payment order', function (): void {
            $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
            $user = User::factory()->create();

            // Featured price: 85,000 (15% discount from 100,000)
            $product = ProductDeliveryOption::factory()->create([
                'product_id'              => $this->product->id,
                'status'                  => PublicationStatusEnum::PUBLISHED,
                'price'                   => 100000,
                'featured_price'          => 85000,
                'prepayment_amount'       => 20000,
                'is_prepayment_available' => true,
            ]);

            $orderData = [
                'status'      => OrderStatusEnum::PROCESSING->value,
                'customer_id' => $user->id,
                'items'       => [
                    [
                        'product_delivery_option_id' => $product->id,
                        'payment_type'               => OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                        'discount_amount'            => 0,
                        'qty_ordered'                => 1,
                        'tax_amount'                 => 0,
                    ],
                ],
            ];

            $response = $this->postJson(route('api.v1.admin.orders.store'), $orderData);

            $response->assertStatus(201)
                ->assertJsonPath('data.grand_total', 20000)
                ->assertJsonPath('data.subtotal', 100000) // Receipt goods value
                ->assertJsonPath('data.total_product_discount', 0) // NO product discount for pre-payment
                ->assertJsonPath('data.total_cart_discount', 0)
                ->assertJsonPath('data.total_discount', 0)
                ->assertJsonPath('data.balance_due', 20000)
                ->assertJsonPath('data.prepayment_remainder', 80000);
        });

        it('returns OrderItemData computed fields correctly for featured price and coupon', function (): void {
            $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
            $user = User::factory()->create();

            // Featured price: 85,000 (15,000 product discount)
            $product = ProductDeliveryOption::factory()->create([
                'product_id'                => $this->product->id,
                'status'                    => PublicationStatusEnum::PUBLISHED,
                'price'                     => 100000,
                'is_featured'               => true,
                'featured_price'            => 85000,
                'featured_price_start_date' => now()->subDay(),
                'featured_price_end_date'   => now()->addDay(),
            ]);

            // Create coupon: 10% off cart
            $couponPromotion = App\Models\DiscountPromotion::factory()->create([
                'type'      => 'cart_checkout',
                'is_active' => true,
            ]);

            $couponPromotion->rules()->create([
                'type'          => 'action',
                'handler'       => 'apply_percentage_off',
                'configuration' => ['percentage' => 10],
            ]);

            $coupon = App\Models\DiscountCoupon::factory()->create([
                'discount_promotion_id' => $couponPromotion->id,
                'code'                  => 'TEST10',
            ]);

            $orderData = [
                'status'              => OrderStatusEnum::PENDING->value,
                'customer_id'         => $user->id,
                'applied_coupon_code' => 'TEST10',
                'items'               => [
                    [
                        'product_delivery_option_id' => $product->id,
                        'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                        'qty_ordered'                => 1,
                    ],
                ],
            ];

            $response = $this->postJson(route('api.v1.admin.orders.store'), $orderData);

            $response->assertStatus(201);

            $item = $response->json('data.items.0');

            // Product discount: 100,000 - 85,000 = 15,000
            // Cart discount (10% of 85,000): 8,500
            // Final price: 85,000 - 8,500 = 76,500
            expect($item['original_price'])->toBe(100000)
                ->and($item['price'])->toBe(100000) // ALWAYS base price
                ->and($item['base_price_amount'])->toBe(100000)
                ->and($item['paid_amount'])->toBe(76500)
                ->and($item['product_discount_amount'])->toBe(15000)
                ->and($item['discount_amount'])->toBe(8500) // Cart discount
                ->and($item['total_discount_amount'])->toBe(23500) // 15,000 + 8,500
                ->and($item['total'])->toBe(76500); // 100,000 - 23,500
        });

        it('can show an order with permissions', function (): void {
            $this->authorized_user([PermissionEnum::ORDER_VIEW->value]);
            $order = Order::factory()->create([
                'grand_total' => 5000,
            ]);

            $response = $this->getJson(route('api.v1.admin.orders.show', ['order' => $order->id]));
            $response->assertStatus(200)
                ->assertJsonStructure([
                    'message',
                    'data' => ['id', 'payment_status', 'grand_total', 'balance_due'],
                ])
                ->assertJsonPath('data.id', $order->id);
        });

        it('can update an order with permissions', function (): void {
            $this->authorized_user([
                PermissionEnum::ORDER_UPDATE->value,
            ]);
            $user  = User::factory()->create();
            $order = Order::factory()->create([
                'customer_id'         => $user->id,
                'status'              => OrderStatusEnum::PENDING->value,
                'applied_coupon_code' => 'OLD_COUPON',
                'admin_notes'         => 'Old notes',
                'grand_total'         => 1000,
            ]);
            $prdouct_delivery_option = ProductDeliveryOption::factory()->create([
                'price' => 1000,
            ]);
            $order->items()->create([
                'product_delivery_option_id' => $prdouct_delivery_option->id,
                'qty_ordered'                => 1,
                'name'                       => 'Test Product',
                'sku'                        => 'TEST_SKU',
                'vendor_id'                  => App\Models\Vendor::factory()->create()->id,
                'product_data_snapshot_json' => [],
                'price'                      => 1000,
                'total'                      => 1000,
                'discount_amount'            => 0,
                'tax_amount'                 => 0,
                'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
            ]);
            $order->items->each(function ($item) use ($user): void {
                $item->enrollment()->create([
                    'customer_id'                => $user->id,
                    'order_id'                   => $item->order_id,
                    'product_delivery_option_id' => $item->product_delivery_option_id,
                    'enrollment_status'          => App\Enums\EnrollmentStatusEnum::ACTIVE,
                ]);
            });

            $updateData = [
                'status' => OrderStatusEnum::CANCELLED->value,
            ];
            Event::fake([
                App\Events\OrderStatusUpdatedEvent::class,
            ]);
            $response = $this->putJson(route('api.v1.admin.orders.update', ['order' => $order->id]), $updateData);
            $response->assertStatus(200)
                ->assertJsonStructure([
                    'message',
                    'data' => [
                        'id', 'increment_id', 'status', 'customer_id', 'customer_email', 'customer_phone',
                        'customer_first_name', 'customer_last_name', 'customer_snapshot', 'subtotal',
                        'discount_amount', 'tax_amount', 'grand_total', 'applied_coupon_code', 'admin_notes',
                        'items', 'created_at', 'updated_at',
                    ],
                    'metadata',
                ])
                ->assertJsonPath('data.status.value', OrderStatusEnum::CANCELLED->value)
                ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::CANCELLED->value)
                ->assertJsonPath('data.id', $order->id);
            Event::assertDispatched(App\Events\OrderStatusUpdatedEvent::class);
            $this->assertDatabaseHas('orders', [
                'id'     => $order->id,
                'status' => OrderStatusEnum::CANCELLED->value,
            ]);
            $order->items->each(function ($item) use ($user): void {
                $this->assertDatabaseHas('enrollments', [
                    'customer_id'                => $user->id,
                    'order_id'                   => $item->order_id,
                    'product_delivery_option_id' => $item->product_delivery_option_id,
                    'enrollment_status'          => App\Enums\EnrollmentStatusEnum::CANCELLED,
                ]);
            });

        });

        it('refuses to reopen a cancelled order', function (): void {
            $this->authorized_user([
                PermissionEnum::ORDER_UPDATE->value,
            ]);
            $order = Order::factory()->create([
                'status'           => OrderStatusEnum::CANCELLED,
                'cancelled_at'     => now()->subHour(),
                'cancelled_reason' => App\Enums\Order\OrderCancellationReasonEnum::ADMIN,
            ]);

            $this->putJson(route('api.v1.admin.orders.update', ['order' => $order->id]), [
                'status' => OrderStatusEnum::PENDING->value,
            ])->assertStatus(422)
                ->assertJsonPath('message', __('messages.order.cancelled_orders_cannot_be_reopened'));

            $order->refresh();
            expect($order->status)->toBe(OrderStatusEnum::CANCELLED)
                ->and($order->cancelled_at)->not->toBeNull()
                ->and($order->cancelled_reason)->toBe(App\Enums\Order\OrderCancellationReasonEnum::ADMIN);
        });

        it('can delete an order with permissions', function (): void {
            $this->authorized_user([
                PermissionEnum::ORDER_DELETE->value,
            ]);
            $user    = User::factory()->create();
            $order   = Order::factory()->create(['customer_id' => $user->id, 'status' => OrderStatusEnum::PENDING]);
            $product = ProductDeliveryOption::factory()->create();
            $item    = OrderItem::factory()->create(
                [
                    'order_id'                   => $order->id,
                    'product_delivery_option_id' => $product->id,
                    'qty_ordered'                => 1,
                    'name'                       => 'Delete Product',
                    'sku'                        => 'SKU_DELETE',
                    'vendor_id'                  => App\Models\Vendor::factory()->create()->id,
                    'product_data_snapshot_json' => [],
                    'price'                      => 1000,
                    'discount_amount'            => 0,
                    'tax_amount'                 => 0,
                    'total'                      => 1000,
                    'status'                     => OrderItemStatusEnum::PENDING,
                ]
            );
            $item->enrollment()->create([
                'customer_id'                => $user->id,
                'order_id'                   => $item->order_id,
                'product_delivery_option_id' => $item->product_delivery_option_id,
                'enrollment_status'          => App\Enums\EnrollmentStatusEnum::ACTIVE,
            ]);
            $response = $this->deleteJson(route('api.v1.admin.orders.destroy', ['order' => $order->id]));
            $response->assertStatus(204);
            $this->assertDatabaseMissing('orders', [
                'id' => $order->id,
            ]);
            $this->assertDatabaseMissing('order_items', [
                'order_id' => $order->id,
            ]);

            $this->assertDatabaseMissing('enrollments', ['order_id' => $order->id]);

        });
        it('can not delete an order with payments', function (): void {
            $this->authorized_user([
                PermissionEnum::ORDER_DELETE->value,
            ]);
            $user  = User::factory()->create();
            $order = Order::factory()->create(['customer_id' => $user->id, 'status' => OrderStatusEnum::PENDING])
                ->fresh();
            $product = ProductDeliveryOption::factory()->create()->fresh();
            $item    = OrderItem::factory()->create(
                [
                    'order_id'                   => $order->id,
                    'product_delivery_option_id' => $product->id,
                    'qty_ordered'                => 1,
                    'name'                       => 'Delete Product',
                    'sku'                        => 'SKU_DELETE',
                    'vendor_id'                  => App\Models\Vendor::factory()->create()->id,
                    'product_data_snapshot_json' => [],
                    'price'                      => 1000,
                    'discount_amount'            => 0,
                    'tax_amount'                 => 0,
                    'total'                      => 1000,
                    'status'                     => OrderItemStatusEnum::COMPLETED,
                ]
            );
            $order->payments()->create([
                'amount'      => 1000,
                'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
                'status'      => PaymentStatusEnum::COMPLETED->value,
                'admin_notes' => 'Test payment',
                'created_by'  => null,
                'customer_id' => $user->id,
            ]);
            $item->enrollment()->create([
                'customer_id'                => $user->id,
                'order_id'                   => $item->order_id,
                'product_delivery_option_id' => $item->product_delivery_option_id,
                'enrollment_status'          => App\Enums\EnrollmentStatusEnum::ACTIVE,
            ]);
            $response = $this->deleteJson(route('api.v1.admin.orders.destroy', ['order' => $order->id]));
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(
                [
                    'order' => __('messages.order.cannot_delete_order_with_payments',
                        ['order_id' => $order->increment_id]),
                ]
            );
            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
            ]);
            $this->assertDatabaseHas('order_items', [
                'order_id' => $order->id,
            ]);

            $this->assertDatabaseHas('enrollments', ['order_id' => $order->id]);
            $this->assertDatabaseHas('payments', ['order_id' => $order->id]);

        });
        it('can not delete a non PENDING order', function (): void {
            $this->authorized_user([
                PermissionEnum::ORDER_DELETE->value,
            ]);
            $user  = User::factory()->create();
            $order = Order::factory()->create(['customer_id' => $user->id, 'status' => OrderStatusEnum::COMPLETED])
                ->fresh();
            $product = ProductDeliveryOption::factory()->create()->fresh();
            $item    = OrderItem::factory()->create(
                [
                    'order_id'                   => $order->id,
                    'product_delivery_option_id' => $product->id,
                    'qty_ordered'                => 1,
                    'name'                       => 'Delete Product',
                    'sku'                        => 'SKU_DELETE',
                    'vendor_id'                  => App\Models\Vendor::factory()->create()->id,
                    'product_data_snapshot_json' => [],
                    'price'                      => 1000,
                    'discount_amount'            => 0,
                    'tax_amount'                 => 0,
                    'total'                      => 1000,
                    'status'                     => OrderItemStatusEnum::COMPLETED,
                ]
            );
            $response = $this->deleteJson(route('api.v1.admin.orders.destroy', ['order' => $order->id]));
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(
                ['order' => __('messages.order.cannot_delete_non_pending_order')]
            );
            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
            ]);
            $this->assertDatabaseHas('order_items', [
                'order_id' => $order->id,
            ]);

        });
    });

    it('cannot access CRUD routes without permissions', function (): void {
        $this->unauthorized_user();
        $order = Order::factory()->create();

        $this->getJson(route('api.v1.admin.orders.index'))->assertStatus(403);
        $this->getJson(route('api.v1.admin.orders.show', ['order' => $order->id]))->assertStatus(403);
        $this->deleteJson(route('api.v1.admin.orders.destroy', ['order' => $order->id]))->assertStatus(403);
        $this->putJson(route('api.v1.admin.orders.update', ['order' => $order->id]),
            [
                'status' => OrderStatusEnum::PENDING->value,
            ]
        )->assertStatus(403);
        $this->postJson(route('api.v1.admin.orders.store'), [
            'status'      => OrderStatusEnum::PENDING->value,
            'customer_id' => User::factory()->create()->id,
            'items'       => [
                [
                    'product_delivery_option_id' => ProductDeliveryOption::factory()->create()->id,
                    'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    'discount_amount'            => 0,
                    'qty_ordered'                => 1,
                    'tax_amount'                 => 0,
                ],
            ],
        ])->assertStatus(403);
    });

    it('validates top-level required fields on create', function (): void {
        $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
        $response = $this->postJson(route('api.v1.admin.orders.store'), []);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status', 'customer_id', 'items']);
    });

    it('validates required item fields on create', function (): void {
        $this->authorized_user([PermissionEnum::ORDER_CREATE->value]);
        $user = User::factory()->create();
        $data = [
            'status'      => OrderStatusEnum::PENDING->value,
            'customer_id' => $user->id,
            'items'       => [
                [/* item missing all required fields */],
            ],
        ];
        $response = $this->postJson(route('api.v1.admin.orders.store'), $data);
        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.product_delivery_option_id',
                'items.0.payment_type',
            ]);
    });
});

it('reports a fully refunded order with a retained deduction as refunded and zero unrefunded', function (): void {
    $this->authorized_user([PermissionEnum::ORDER_VIEW->value]);

    $user  = User::factory()->create();
    $order = Order::factory()->create([
        'customer_id'    => $user->id,
        'status'         => OrderStatusEnum::REFUNDED->value,
        'subtotal'       => 3_872_000,
        'grand_total'    => 3_872_000,
        'total_refunded' => 2_710_000,
    ]);

    $item = OrderItem::factory()->create([
        'order_id'         => $order->id,
        'status'           => OrderItemStatusEnum::REFUNDED->value,
        'qty_ordered'      => 1,
        'price'            => 3_872_000,
        'total'            => 3_872_000,
        'pricing_metadata' => [
            'base_price_amount' => 3_872_000,
            'paid_amount'       => 3_872_000,
        ],
    ]);

    Refund::factory()->create([
        'order_id'         => $order->id,
        'order_item_id'    => $item->id,
        'customer_id'      => $user->id,
        'amount'           => 2_710_000,
        'deduction_amount' => 1_162_000,
        'status'           => RefundStatusEnum::COMPLETED->value,
    ]);

    Payment::factory()->create([
        'order_id'    => $order->id,
        'customer_id' => $user->id,
        'amount'      => 3_872_000,
        'method'      => PaymentMethodEnum::BANK_TRANSFER->value,
        'status'      => PaymentStatusEnum::COMPLETED->value,
    ]);

    $response = $this->getJson(route('api.v1.admin.orders.show', ['order' => $order->id]));

    $response->assertOk()
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::REFUNDED->value)
        ->assertJsonPath('data.total_refunded', 2_710_000)
        ->assertJsonPath('data.total_deduction', 1_162_000)
        ->assertJsonPath('data.unrefunded_amount', 0)
        ->assertJsonPath('data.refunds.0.deduction_amount', 1_162_000);

    // The comparison stays available as data: returned + retained + outstanding
    // accounts for every rial the customer paid.
    $data = $response->json('data');
    expect($data['total_refunded'] + $data['total_deduction'] + $data['unrefunded_amount'])
        ->toBe($data['total_paid']);

    it('exposes product identity on order lines and filters orders by product scope', function (): void {
        $this->authorized_user([PermissionEnum::ORDER_VIEW_ANY->value]);

        $product = Product::factory()->create(['name' => 'کارگاه هندسه و توپولوژی - زمستان ۱۴۰۳']);
        $option  = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'name'       => 'دسترسی آنلاین به کارگاه ریاضیات',
            'sku'        => 'GEO-ONLINE-1',
        ]);
        $other = ProductDeliveryOption::factory()->create([
            'name' => 'دسترسی آنلاین به دوره نامرتبط',
            'sku'  => 'UNRELATED-1',
        ]);

        $order = Order::factory()->create(['increment_id' => 'GEO-1001']);
        $order->items()->create([
            'product_delivery_option_id' => $option->id,
            'qty_ordered'                => 1,
            'name'                       => $product->name,
            'sku'                        => $option->sku,
            'vendor_id'                  => $product->vendor_id,
            'product_data_snapshot_json' => [],
            'price'                      => 1000, 'total' => 1000, 'discount_amount' => 0, 'tax_amount' => 0,
            'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
        ]);

        $otherOrder = Order::factory()->create(['increment_id' => 'OTHER-1002']);

        $otherOrder->items()->create([
            'product_delivery_option_id' => $other->id,
            'qty_ordered'                => 1,
            'name'                       => 'دوره نامرتبط',
            'sku'                        => $other->sku,
            'vendor_id'                  => $other->product->vendor_id,
            'product_data_snapshot_json' => [],
            'price'                      => 2000, 'total' => 2000, 'discount_amount' => 0, 'tax_amount' => 0,
            'payment_type'               => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
        ]);

        $row = $this->getJson(route('api.v1.admin.orders.index', ['filter[product_id]' => $product->id]))
            ->assertOk()->assertJsonCount(1, 'data.data')->json('data.data.0');

        expect($row['increment_id'])->toBe('GEO-1001')
            ->and($row['items'][0]['product_identity']['product_name'])->toBe('کارگاه هندسه و توپولوژی - زمستان ۱۴۰۳')
            ->and($row['items'][0]['product_identity']['productable_type']['value'])->toBe($product->productable_type)
            ->and($row['items'][0]['product_identity']['productable_id'])->toBe($product->productable_id)
            ->and($row['items'][0]['product_identity']['product_delivery_option_name'])
            ->toBe('دسترسی آنلاین به کارگاه ریاضیات')
            ->and($row['items'][0]['product_identity']['product_delivery_option_sku'])->toBe('GEO-ONLINE-1');

        $this->getJson(route('api.v1.admin.orders.index', ['filter[product_delivery_option_id]' => $other->id]))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.increment_id', 'OTHER-1002');

        $this->getJson(route('api.v1.admin.orders.index', [
            'filter[productable_type]' => $product->productable_type,
            'filter[productable_id]'   => $product->productable_id,
        ]))->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.increment_id', 'GEO-1001');

        // One search term covers product name, delivery-option name and SKU.
        $this->getJson(route('api.v1.admin.orders.index', ['filter[product_search]' => 'هندسه']))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.increment_id', 'GEO-1001');

        $this->getJson(route('api.v1.admin.orders.index', ['filter[product_search]' => 'UNRELATED']))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.increment_id', 'OTHER-1002');
    });
});
