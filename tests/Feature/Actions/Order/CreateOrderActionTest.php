<?php

declare(strict_types=1);

// Import all necessary classes at the top
use App\Actions\Admin\Order\CreateOrderAction;
use App\Data\Admin\Discounts\CalculatedOrderItemData;
use App\Data\Admin\Discounts\OrderContextData;
use App\Data\Admin\Order\OrderCreateData;
use App\Data\Admin\Order\OrderItemCreateData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Order\DiscountTypeEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Events\OrderCreatedEvent;
use App\Events\OrderStatusUpdatedEvent;
use App\Models\Bundle;
use App\Models\DiscountCoupon;
use App\Models\DiscountPromotion;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\User;
use App\Services\Discounts\OrderCalculationService;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

// Or your specific status enum

// Using Pest for cleaner assertions

describe('CreateOrderAction', function (): void {

    beforeEach(function (): void {
        Event::fake([OrderCreatedEvent::class]);
    });

    it('creates an order and pending enrollments successfully', function (): void {
        $user     = User::factory()->create();
        $product1 = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $product2 = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $deliveryOption1 = ProductDeliveryOption::factory()->create([
            'product_id'              => $product1->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'capacity'                => 20,
            'price'                   => 50000,
            'is_prepayment_available' => false,

        ]);
        $deliveryOption2 = ProductDeliveryOption::factory()->create([
            'product_id'              => $product2->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'capacity'                => 20,
            'price'                   => 25000,
            'is_prepayment_available' => false,
        ]);

        $items = [
            new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption1->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            ),

            new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption2->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            ),
        ];

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: $items,
            applied_coupon_code: null,
            admin_notes: 'Test notes'
        );

        $action = app()->make(CreateOrderAction::class);
        $order  = $action->handle($data);

        expect($order)->toBeInstanceOf(Order::class);
        \Pest\Laravel\assertDatabaseHas('orders', [
            'id'                  => $order->id,
            'customer_id'         => $user->id,
            'status'              => OrderStatusEnum::PENDING->value,
            'total_item_count'    => 2,
            'total_qty_ordered'   => 2,
            'subtotal'            => 75000,
            'discount_amount'     => 0,
            'tax_amount'          => 0,
            'grand_total'         => 75000,
            'applied_coupon_code' => null,
        ]);

        // --- Assertions for Order Items ---
        expect($order->items)->toHaveCount(2);
        \Pest\Laravel\assertDatabaseHas('order_items', [
            'order_id'                   => $order->id,
            'product_delivery_option_id' => $deliveryOption1->id,
            'qty_ordered'                => 1,
            'price'                      => 50000,
            'discount_amount'            => 0,
            'tax_amount'                 => 0,
            'total'                      => 50000,
            'status'                     => OrderItemStatusEnum::PENDING->value,
        ]);
        \Pest\Laravel\assertDatabaseHas('order_items', [
            'order_id'                   => $order->id,
            'product_delivery_option_id' => $deliveryOption2->id,
            'qty_ordered'                => 1,
            'total'                      => 25000,
            'status'                     => OrderItemStatusEnum::PENDING->value,
        ]);

        \Pest\Laravel\assertDatabaseEmpty('enrollments');
        \Pest\Laravel\assertDatabaseEmpty('enrollments');

        Event::assertNotDispatched(OrderCreatedEvent::class, fn ($event): bool => $event->order->id === $order->id);
    });

    it('throws validation exception if product capacity is exceeded', function (): void {
        $user    = User::factory()->create();
        $product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 1,
        ]); // Only 1 seat

        Enrollment::factory()->create([
            'product_delivery_option_id' => $deliveryOption->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        ]);

        $items = [
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment', qty_ordered: 1),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.insufficient_capacity', [
                'product'   => $deliveryOption->name,
                'available' => 0,
            ]));
    });

    it('reserves seats on the delivery option when the order is created', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'capacity'                => 10,
            'price'                   => 50000,
            'allow_multiple_quantity' => true,
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 2,
            )],
            applied_coupon_code: null,
            admin_notes: null,
        );

        app(CreateOrderAction::class)->handle($data);

        expect($deliveryOption->fresh()->reserved_count)->toBe(2);
    });

    it('blocks an order when seats are already reserved by an unpaid order', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 2,
        ]);

        // Simulate a prior pending order holding both seats
        $deliveryOption->update(['reserved_count' => 2]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            )],
            applied_coupon_code: null,
            admin_notes: null,
        );

        expect(fn () => app(CreateOrderAction::class)->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.insufficient_capacity', [
                'product'   => $deliveryOption->name,
                'available' => 0,
            ]));
    });

    it('throws validation exception if product or delivery option is not published', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::DRAFT]);
        $deliveryOption = ProductDeliveryOption::factory()->create(['product_id' => $product->id]);

        $items = [
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment'),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class,
                __('messages.order.item_not_available', ['product' => $deliveryOption->name]));
    });

    it('throws validation exception if an active enrollment already exists for an item', function (): void {
        $user           = User::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create();

        // Setup: Create a pre-existing ACTIVE enrollment for this user and item.
        Enrollment::factory()->create([
            'customer_id'                => $user->id,
            'product_delivery_option_id' => $deliveryOption->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        ]);

        $items = [
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment'),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.items_already_purchased_or_active', [
                'products' => $deliveryOption->product->name,
            ]));
    });

    it('throws validation exception for unavailable pre-payment option', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'is_prepayment_available' => false,
        ]);

        $items = [
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.prepayment_not_available', [
                'product' => $deliveryOption->name,
            ]));
    });

    it('throws InvalidArgumentException if a delivery option ID does not exist', function (): void {
        $user  = User::factory()->create();
        $items = [
            new OrderItemCreateData(product_delivery_option_id: 99999, payment_type: 'full_payment'),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(InvalidArgumentException::class);
    });

    it('throws validation exception with a list of all products for multiple duplicate enrollments', function (): void {
        $user            = User::factory()->create();
        $deliveryOption1 = ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::PUBLISHED,
            'name'   => 'Course A',
        ]);
        $deliveryOption2 = ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::PUBLISHED,
            'name'   => 'Course B',
        ]);

        // Setup: Create TWO pre-existing active enrollments
        Enrollment::factory()->create([
            'customer_id'                => $user->id,
            'product_delivery_option_id' => $deliveryOption1->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        ]);
        Enrollment::factory()->create([
            'customer_id'                => $user->id,
            'product_delivery_option_id' => $deliveryOption2->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        ]);

        // Attempt to create an order with both of these items again
        $items = [
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption1->id, payment_type: 'full_payment'),
            new OrderItemCreateData(product_delivery_option_id: $deliveryOption2->id, payment_type: 'full_payment'),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.items_already_purchased_or_active',
                [
                    'products' => collect([
                        $deliveryOption1->product->name,
                        $deliveryOption2->product->name,
                    ])->sort()->join(', '),
                ]
            )
            );
    });

    it('throws ValidationException if a delivery option deosn\'t allow more than 1 quantity', function (): void {
        $user = User::factory()->create();

        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
        ]);

        $items = [
            new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                qty_ordered: 2),
        ];
        $data = new OrderCreateData(status: 'pending', customer_id: $user->id, items: $items, applied_coupon_code: null,
            admin_notes: null);

        expect(fn () => (app()->make(CreateOrderAction::class))->handle($data))
            ->toThrow(ValidationException::class, __('messages.order.quantity_not_allowed',
                ['product' => $deliveryOption->name]));
    });

    it('creates an order with a discount from a valid coupon code', function (): void {
        // --- ARRANGE: SETUP THE PROMOTION ---
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'price'      => 50000, // Price is 500.00
        ]);

        // 1. Create the master promotion
        $promotion = DiscountPromotion::factory()->create([
            'name'            => '10% Off All Courses',
            'type'            => 'cart_checkout',
            'is_active'       => true,
            'requires_coupon' => true,
        ]);

        // 2. Create the "Action" rule for this promotion (what it does)
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off', // The key for our Action Handler
            'configuration' => ['percentage' => 10], // Apply 10%
        ]);

        // 3. Create the coupon code linked to the promotion
        $coupon = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'SAVE10',
        ]);

        // --- PREPARE THE DATA DTO ---
        // Note the absence of discount_amount here. It's clean.
        $items = [
            new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1
            ),
        ];

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: $items,
            applied_coupon_code: 'SAVE10',
            admin_notes: null
        );

        // --- ACT ---
        $action = app(CreateOrderAction::class); // Resolve from container to get dependencies
        $order  = $action->handle($data);

        // --- ASSERT ---
        expect($order)->toBeInstanceOf(Order::class);

        // The assertions now check for the result of the PROMOTION's logic.
        \Pest\Laravel\assertDatabaseHas('orders', [
            'id'                  => $order->id,
            'customer_id'         => $user->id,
            'subtotal'            => 50000,
            'discount_amount'     => 5000,  // 10% of 50000
            'grand_total'         => 45000, // 50000 - 5000
            'applied_coupon_code' => 'SAVE10', // Or this might be in the JSON audit column now
        ]);

        \Pest\Laravel\assertDatabaseHas('order_items', [
            'order_id'                   => $order->id,
            'product_delivery_option_id' => $deliveryOption->id,
            'price'                      => 50000,
            'discount_amount'            => 5000,
            'total'                      => 45000,
        ]);

        Event::assertNotDispatched(OrderCreatedEvent::class);
    });
    it('applies no discount if coupon code is invalid', function (): void {
        // Arrange
        $user           = User::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create(['price' => 10000]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment')],
            applied_coupon_code: 'INVALID_CODE',
            admin_notes: null
        );

        // Act
        $order = app(CreateOrderAction::class)->handle($data);

        // Assert
        expect($order->discount_amount)->toBe(0);
        expect($order->grand_total)->toBe(10000);
    });

    it('does not apply discount if a promotion condition is not met', function (): void {
        // Arrange: Create a promotion that requires a cart value of $200
        $user           = User::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create(['price' => 10000]); // Price is only $100

        $promotion = DiscountPromotion::factory()->create(['is_active' => true]);
        $promotion->rules()->create([
            'type'          => 'condition',
            'handler'       => 'cart_value_over',
            'configuration' => ['value' => 20000, 'operator' => '>=', 'measure_whole_commitment' => false],
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 10],
        ]);
        $coupon = DiscountCoupon::factory()->create(['discount_promotion_id' => $promotion->id, 'code' => 'SAVE10']);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment')],
            applied_coupon_code: 'SAVE10',
            admin_notes: null
        );

        // Act
        $order = app(CreateOrderAction::class)->handle($data);

        // Assert: The discount was NOT applied because the cart value was too low
        expect($order->discount_amount)->toBe(0);
        expect($order->grand_total)->toBe(10000);
    });

    it('correctly populates discount audit trail columns', function (): void {
        // Arrange
        $user           = User::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()
            ->create([
                'product_id' => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
                'price'      => 50000,
                'status'     => PublicationStatusEnum::PUBLISHED,
            ]);
        $promotion = DiscountPromotion::factory()->create([
            'name'            => 'Test Sale',
            'is_active'       => true,
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'requires_coupon' => true,
        ]);
        $promotion->rules()->create([
            'type' => 'action', 'handler' => 'apply_percentage_off', 'configuration' => ['percentage' => 10],
        ]);
        $coupon = DiscountCoupon::factory()->create(['discount_promotion_id' => $promotion->id, 'code' => 'AUDIT_TEST']);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(product_delivery_option_id: $deliveryOption->id, payment_type: 'full_payment')],
            applied_coupon_code: 'AUDIT_TEST',
            admin_notes: null
        );

        // Debug: Check that promotion exists with the right coupon
        expect($promotion->coupons()->where('code', 'AUDIT_TEST')->exists())->toBeTrue('Coupon not found for promotion');

        // Act
        $order = app(CreateOrderAction::class)->handle($data);

        // Debug: Check if any discount was actually applied
        expect($order->discount_amount)->toBeGreaterThan(0, 'No discount was applied - promotion not found or conditions failed');

        // Assert
        $orderItem = $order->items->first();

        // For CART_CHECKOUT type, both cart-level and item-level details should be populated
        expect($order->applied_cart_discounts_json)->toBe([
            [
                'promotion_id'   => $promotion->id,
                'promotion_name' => 'Test Sale',
                'applied_amount' => 5000, // 10% of 50000
                'coupon_code'    => 'AUDIT_TEST',
            ],
        ]);
        expect($orderItem->applied_discount_details_json)->toBe([
            [
                'promotion_id'   => $promotion->id,
                'promotion_name' => 'Test Sale',
                'applied_amount' => 5000, // 10% of 50000
                'coupon_code'    => 'AUDIT_TEST',
            ],
        ]);
    });
    it('correctly calculates grand total for a mixed payment type order', function (): void {
        // This test covers the prepayment logic in the grand_total calculation (line 89).
        $user = User::factory()->create();

        $fullPaymentOption = ProductDeliveryOption::factory()->create([
            'product_id'              => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 10000,
            'is_prepayment_available' => false,
        ]);
        $prePaymentOption = ProductDeliveryOption::factory()->create([
            'product_id'              => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 2000, // The billable amount
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $fullPaymentOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1
                ),
                new OrderItemCreateData(
                    product_delivery_option_id: $prePaymentOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1
                ),
            ]
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // Assert: The grand_total is the sum of the full price and the prepayment amount.
        expect($order->grand_total)->toBe(12000); // 10000 (full) + 2000 (prepayment)

        // Verify that the prepayment item was processed correctly
        $prepaymentItem = $order->items->where('product_delivery_option_id', $prePaymentOption->id)->first();
        expect($prepaymentItem->payment_type)->toBe(OrderItemPaymentTypeEnum::PRE_PAYMENT);

    });

    it('creates an order with cart-level discounts applied', function (): void {
        // This test covers line 253 (calculateTotalDiscountFromContext method)
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'price'      => 50000,
            'status'     => PublicationStatusEnum::PUBLISHED,
        ]);

        // Create a promotion with discount
        $promotion = DiscountPromotion::factory()->create([
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'is_active'       => true,
            'requires_coupon' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 10],
        ]);

        $coupon = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'SAVE10',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $deliveryOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1
                ),
            ],
            applied_coupon_code: 'SAVE10'
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // This should trigger the calculateTotalDiscountFromContext method (line 253)
        expect($order->discount_amount)->toBe(5000); // 10% of 50000
        expect($order->grand_total)->toBe(45000); // 50000 - 5000
        expect($order->applied_coupon_code)->toBe('SAVE10');

        // Verify the individual item also has the discount
        $orderItem = $order->items->first();
        expect($orderItem->discount_amount)->toBe(5000);
        expect($orderItem->total)->toBe(45000);
    });

    it('does not increment usage counts if no promotion was evaluated', function (): void {
        // This test covers the `if (! $promotion)` return in `incrementUsageCounts` (line 155).
        $user           = User::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'price'  => 10000,
            'status' => PublicationStatusEnum::PUBLISHED,
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value
            )],
            applied_coupon_code: null, // No coupon code provided to trigger any promotions
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // Since no promotion was applied, incrementUsageCounts should hit the early return (line 155)
        expect($order->applied_coupon_code)->toBeNull();
        expect($order->discount_amount)->toBe(0);
    });

    it('computes discount fields correctly for pre-payment order', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'price'                   => 100000,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 20000,
        ]);

        // Create featured price discount (product-level)
        $promotion = DiscountPromotion::factory()->create();
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $deliveryOption->id,
            'discount_promotion_id'      => $promotion->id,
            'discounted_price'           => 85000, // 15000 product discount
        ]);

        // Create coupon discount (cart-level)
        $couponPromotion = DiscountPromotion::factory()->create();
        $couponPromotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 10],
        ]);
        $coupon = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $couponPromotion->id,
            'code'                  => 'SAVE10',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $deliveryOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1
                ),
            ],
            applied_coupon_code: 'SAVE10'
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // CRITICAL: Pre-payment items do NOT receive product-level OR cart-level discounts
        // Customer pays prepayment_amount now and owes full ORIGINAL price later
        expect($order->grand_total)->toBe(20000); // Only prepayment amount
        expect($order->subtotal)->toBe(100000); // Original full price
        expect($order->total_product_discount)->toBe(0); // NO product discount
        expect($order->total_cart_discount)->toBe(0); // NO cart discount
        expect($order->total_discount)->toBe(0); // NO discount at all

        $orderItem = $order->items->first();
        expect($orderItem->price)->toBe(100000); // Shows ORIGINAL price
        expect($orderItem->original_price)->toBe(100000);
        expect($orderItem->product_discount_amount)->toBe(0); // NO product discount
        expect($orderItem->discount_amount)->toBe(0); // NO cart discount
        expect($orderItem->total_discount_amount)->toBe(0); // NO discount at all
        expect($orderItem->total)->toBe(20000); // Just the prepayment_amount
    });

    it('ignores a flat-amount coupon on a deposit-only order', function (): void {
        $user = User::factory()->create();

        $product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $option  = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'price'                   => 100000,
            'prepayment_amount'       => 20000,
            'is_prepayment_available' => true,
            'capacity'                => 10,
            'status'                  => PublicationStatusEnum::PUBLISHED,
        ]);

        // A flat-amount cart action is the red-before case: it used to be
        // distributed over every non-bundle line, deposit included.
        $promotion = DiscountPromotion::factory()->create([
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'is_active'       => true,
            'requires_coupon' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_fixed_amount_off',
            'configuration' => ['amount' => 100000],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'FLATBIG',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $option->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1,
                ),
            ],
            applied_coupon_code: 'FLATBIG',
        );

        $order = app(CreateOrderAction::class)->handle($data);

        $orderItem = $order->items->first();

        expect($order->grand_total)->toBe(20000)
            ->and($order->discount_amount)->toBe(0)
            ->and($orderItem->discount_amount)->toBe(0)
            ->and($orderItem->total)->toBe(20000)
            ->and($orderItem->pricing_metadata['paid_amount'])->toBe(20000)
            ->and($orderItem->pricing_metadata['cart_discount_amount'])->toBe(0)
            ->and($orderItem->pricing_metadata['total_discount_amount'])->toBe(0);
    });

    it('records no cart discount on the deposit line of a mixed prepayment order', function (): void {
        $user = User::factory()->create();

        $depositProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $depositOption  = ProductDeliveryOption::factory()->create([
            'product_id'              => $depositProduct->id,
            'price'                   => 100000,
            'prepayment_amount'       => 25000,
            'is_prepayment_available' => true,
            'capacity'                => 10,
            'status'                  => PublicationStatusEnum::PUBLISHED,
        ]);

        $fullProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $fullOption  = ProductDeliveryOption::factory()->create([
            'product_id' => $fullProduct->id,
            'price'      => 25000,
            'capacity'   => 10,
            'status'     => PublicationStatusEnum::PUBLISHED,
        ]);

        // A flat-amount coupon would previously have eaten into the deposit line.
        $promotion = DiscountPromotion::factory()->create([
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'is_active'       => true,
            'requires_coupon' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_fixed_amount_off',
            'configuration' => ['amount' => 3000],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'FLAT3K',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $depositOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1,
                ),
                new OrderItemCreateData(
                    product_delivery_option_id: $fullOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1,
                ),
            ],
            applied_coupon_code: 'FLAT3K',
        );

        $order = app(CreateOrderAction::class)->handle($data);

        $depositItem = $order->items->where('product_delivery_option_id', $depositOption->id)->first();
        $fullItem    = $order->items->where('product_delivery_option_id', $fullOption->id)->first();

        // The deposit line agrees with itself: no discount recorded, full deposit billed.
        expect($depositItem->discount_amount)->toBe(0)
            ->and($depositItem->total)->toBe(25000)
            ->and($depositItem->pricing_metadata['paid_amount'])->toBe(25000)
            ->and($depositItem->pricing_metadata['discount_amount'])->toBe(0)
            ->and($depositItem->pricing_metadata['cart_discount_amount'])->toBe(0)
            ->and($depositItem->pricing_metadata['total_discount_amount'])->toBe(0)
            ->and($depositItem->pricing_metadata['product_discount_amount'])->toBe(0)
            // The whole advertised amount lands on the fully paid line.
            ->and($fullItem->discount_amount)->toBe(3000)
            ->and($fullItem->total)->toBe(22000)
            ->and($order->grand_total)->toBe(47000)
            ->and($order->discount_amount)->toBe(3000);
    });

    it('computes discount fields correctly for full payment with featured price and coupon', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'price'      => 100000,
            'status'     => PublicationStatusEnum::PUBLISHED,
        ]);

        // Create featured price discount (product-level): 100000 -> 80000
        $promotion = DiscountPromotion::factory()->create();
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $deliveryOption->id,
            'discount_promotion_id'      => $promotion->id,
            'discounted_price'           => 80000, // 20000 product discount
        ]);

        // Create coupon discount (cart-level): 10% off
        $couponPromotion = DiscountPromotion::factory()->create([
            'type' => DiscountTypeEnum::CART_CHECKOUT,
        ]);
        $couponPromotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 10],
        ]);
        $coupon = DiscountCoupon::factory()->create([
            'discount_promotion_id' => $couponPromotion->id,
            'code'                  => 'EXTRA10',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $deliveryOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1
                ),
            ],
            applied_coupon_code: 'EXTRA10'
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // 80000 - 10% (8000) = 72000
        expect($order->grand_total)->toBe(72000);
        expect($order->subtotal)->toBe(100000); // Catalogue value before any discount
        expect($order->total_product_discount)->toBe(20000); // Featured price discount
        expect($order->total_cart_discount)->toBe(8000); // 10% of 80000
        expect($order->total_discount)->toBe(28000); // 20000 + 8000
        expect($order->prepayment_remainder)->toBe(0)
            ->and($order->balance_due)->toBe(72000)
            ->and($order->payment_status)->toBe(OrderPaymentStatusEnum::PENDING->value);

        $orderItem = $order->items->first();
        expect($orderItem->original_price)->toBe(100000);
        expect($orderItem->price)->toBe(100000); // ALWAYS base price, no discount
        expect($orderItem->product_discount_amount)->toBe(20000); // From pricing_metadata
        expect($orderItem->discount_amount)->toBe(8000); // Cart discount
        expect($orderItem->total_discount_amount)->toBe(28000); // Total both
        expect($orderItem->total)->toBe(72000); // Final price after all discounts
    });

    it('keeps subtotal on the base-priced all-lines total for a mixed cart', function (): void {
        $user    = User::factory()->create();
        $product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        // Full-payment line: 100,000 list, 80,000 after its product-level discount.
        $fullOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'price'      => 100000,
        ]);
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $fullOption->id,
            'discount_promotion_id'      => DiscountPromotion::factory()->create()->id,
            'discounted_price'           => 80000,
        ]);

        // Deposit line: 50,000 course price, 10,000 deposit.
        $depositOption = ProductDeliveryOption::factory()->create([
            'product_id'              => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 10000,
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $fullOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1
                ),
                new OrderItemCreateData(
                    product_delivery_option_id: $depositOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1
                ),
            ],
            applied_coupon_code: null,
            admin_notes: null,
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // The balance/refund reference stays the base-priced all-lines value:
        // 100,000 list + 50,000 list. The billable total uses the effective
        // amounts: 80,000 discounted line + 10,000 deposit.
        expect($order->grand_total)->toBe(90000)
            ->and($order->subtotal)->toBe(150000)
            ->and($order->prepayment_remainder)->toBe(40000)
            ->and($order->balance_due)->toBe(90000);
    });

    it('keeps the receipt invariant for a discounted line, a deposit line and a coupon', function (): void {
        $user = User::factory()->create();

        // Full-payment line: 100,000 list, 80,000 after its product-level discount.
        $fullOption = ProductDeliveryOption::factory()->create([
            'product_id' => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'price'      => 100000,
        ]);
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $fullOption->id,
            'discount_promotion_id'      => DiscountPromotion::factory()->create()->id,
            'discounted_price'           => 80000,
        ]);

        // Deposit line: 50,000 course price, 10,000 deposit.
        $depositOption = ProductDeliveryOption::factory()->create([
            'product_id'              => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 10000,
        ]);

        // 10 % cart coupon, applied to the discountable full-payment line only.
        $promotion = DiscountPromotion::factory()->create([
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'is_active'       => true,
            'requires_coupon' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 10],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'MIXED10',
        ]);

        $order = app(CreateOrderAction::class)->handle(new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $fullOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1,
                ),
                new OrderItemCreateData(
                    product_delivery_option_id: $depositOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1,
                ),
            ],
            applied_coupon_code: 'MIXED10',
        ));

        // Catalogue 150,000; discount 20,000 product + 8,000 coupon; deposit
        // remainder 40,000; the bill is 72,000 effective + 10,000 deposit.
        expect($order->subtotal)->toBe(150000)
            ->and($order->prepayment_remainder)->toBe(40000)
            ->and($order->grand_total)->toBe(82000)
            ->and(
                $order->subtotal
                - $order->total_discount
                - $order->prepayment_remainder
                + $order->tax_amount
            )->toBe($order->grand_total);
    });

    it('evaluates a cart-value threshold on the same basis as the cart preview', function (): void {
        // Same cart and promotion as the cart-preview agreement test: a
        // product-discounted full-payment line (80,000 effective) plus a
        // deposit line (10,000 deposit, 50,000 course price).
        $user    = User::factory()->create();
        $product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $fullOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'price'      => 100000,
        ]);
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $fullOption->id,
            'discount_promotion_id'      => DiscountPromotion::factory()->create()->id,
            'discounted_price'           => 80000,
        ]);

        $depositOption = ProductDeliveryOption::factory()->create([
            'product_id'              => Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED])->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 10000,
        ]);

        // 120,000 sits between the effective all-lines value (90,000) and the
        // base-priced all-lines total (150,000), so only the new basis fails it.
        $promotion = DiscountPromotion::factory()->create([
            'type'            => DiscountTypeEnum::CART_CHECKOUT,
            'is_active'       => true,
            'requires_coupon' => true,
            'starts_at'       => now()->subDay(),
            'ends_at'         => now()->addDay(),
        ]);
        $promotion->rules()->create([
            'type'          => 'condition',
            'handler'       => 'cart_value_over',
            'configuration' => [
                'value'                    => 120000,
                'operator'                 => '>=',
                'measure_whole_commitment' => true,
            ],
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'apply_percentage_off',
            'configuration' => ['percentage' => 5],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'BASIS120',
            'is_active'             => true,
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $fullOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1
                ),
                new OrderItemCreateData(
                    product_delivery_option_id: $depositOption->id,
                    payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                    qty_ordered: 1
                ),
            ],
            applied_coupon_code: 'BASIS120',
        );

        $order = app(CreateOrderAction::class)->handle($data);

        // 5% of the discountable 80,000 line would be 4,000 if the base-priced
        // all-lines total still decided the threshold.
        expect($order->discount_amount)->toBe(0)
            ->and($order->grand_total)->toBe(90000);
    });

    it('creates enrollments when the order is created as completed', function (): void {
        Event::fake([OrderCreatedEvent::class, OrderStatusUpdatedEvent::class]);

        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => false,
        ]);

        $order = app(CreateOrderAction::class)->handle(new OrderCreateData(
            status: OrderStatusEnum::COMPLETED->value,
            customer_id: $user->id,
            items: [
                new OrderItemCreateData(
                    product_delivery_option_id: $deliveryOption->id,
                    payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                    qty_ordered: 1,
                ),
            ],
        ));

        $item = $order->fresh()->items->first();

        expect($item->status)->toBe(OrderItemStatusEnum::COMPLETED)
            ->and($item->enrollment)->not->toBeNull()
            ->and($item->enrollment->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE);
        Event::assertDispatched(OrderStatusUpdatedEvent::class);
    });

    it('does not create enrollments', function (): void {
        $user           = User::factory()->create();
        $product        = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $product->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'price'                   => 50000,
            'is_prepayment_available' => false,
        ]);

        $items = [
            new OrderItemCreateData(
                product_delivery_option_id: $deliveryOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            ),
        ];

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: $items,
        );

        $action = app(CreateOrderAction::class);
        $order  = $action->handle($data);

        $order->load('items');
        $orderItem = $order->items->first();

        $enrollmentCount = Enrollment::where('order_item_id', $orderItem->id)->count();
        expect($enrollmentCount)->toBe(0);
    });

    it('creates an order when a discount action injects a non-gift calculated item without an input DTO', function (): void {
        // A future action (bundle/upsell) injects a line item that is NOT a
        // gift and has no matching OrderItemCreateData in the request. The
        // action must fall back to the calculated item's properties instead
        // of passing null into validateItem() (regression for #43).
        $user            = User::factory()->create();
        $product         = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $injectedProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $inputOption = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
            'price'      => 50000,
        ]);
        $injectedOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $injectedProduct->id,
            'status'                  => PublicationStatusEnum::PUBLISHED,
            'capacity'                => 20,
            'price'                   => 30000,
            'is_prepayment_available' => true,
            'prepayment_amount'       => 10000,
            'allow_multiple_quantity' => true,
        ]);

        $calculatedItems = collect([
            new CalculatedOrderItemData(
                product_delivery_option: $inputOption,
                qty: 1,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT,
                price: 50000,
                total: 50000,
            ),
            new CalculatedOrderItemData(
                product_delivery_option: $injectedOption,
                qty: 2,
                payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT,
                price: 30000,
                total: 20000, // 2 x prepayment_amount
            ),
        ]);

        $context = new OrderContextData(
            customer: $user,
            items: $calculatedItems,
            subtotal_full_payment_items: 50000,
            subtotal_all_items: 110000,
        );

        $mock = Mockery::mock(OrderCalculationService::class);
        // CreateOrderAction calculates once to lock the relevant PDO rows and
        // a second time inside the transaction so order totals reflect the
        // locked, current pricing state.
        $mock->shouldReceive('calculate')->twice()->andReturn($context);
        $this->app->instance(OrderCalculationService::class, $mock);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $inputOption->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            )],
            applied_coupon_code: null,
            admin_notes: null,
        );

        $order = app(CreateOrderAction::class)->handle($data);

        expect($order)->toBeInstanceOf(Order::class);

        $injectedItem = $order->items->where('product_delivery_option_id', $injectedOption->id)->first();
        expect($injectedItem)->not->toBeNull()
            ->and($injectedItem->qty_ordered)->toBe(2)
            ->and($injectedItem->payment_type)->toBe(OrderItemPaymentTypeEnum::PRE_PAYMENT);
    });

    it('validates injected gift line items as full payment with quantity one', function (): void {
        $user        = User::factory()->create();
        $product     = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $giftProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $option = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
            'price'      => 50000,
        ]);
        $giftOption = ProductDeliveryOption::factory()->create([
            'product_id' => $giftProduct->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
            'price'      => 5000,
        ]);

        $promotion = DiscountPromotion::factory()->create([
            'type'      => DiscountTypeEnum::CART_CHECKOUT,
            'is_active' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'gift_product',
            'configuration' => ['product_delivery_option_id' => $giftOption->id],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'GIFTME',
        ]);

        $data = new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $option->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            )],
            applied_coupon_code: 'GIFTME',
            admin_notes: null,
        );

        $order = app(CreateOrderAction::class)->handle($data);

        expect($order)->toBeInstanceOf(Order::class);

        $giftItem = $order->items->where('product_delivery_option_id', $giftOption->id)->first();
        expect($giftItem)->not->toBeNull()
            ->and($giftItem->qty_ordered)->toBe(1)
            ->and($giftItem->payment_type)->toBe(OrderItemPaymentTypeEnum::FULL_PAYMENT)
            ->and($giftItem->total)->toBe(0);
    });

    it('keeps the receipt invariant for a gift line that also carries a featured price', function (): void {
        $user        = User::factory()->create();
        $product     = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
        $giftProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

        $option = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
            'price'      => 50000,
        ]);
        $giftOption = ProductDeliveryOption::factory()->create([
            'product_id' => $giftProduct->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'capacity'   => 20,
            'price'      => 5000,
        ]);

        // The gift product carries a product-level markdown of its own. The gift
        // is already 100 % discounted at cart level, so counting the product
        // discount as well would subtract it twice.
        App\Models\ProductDeliveryOptionDiscountPrice::factory()->create([
            'product_delivery_option_id' => $giftOption->id,
            'discount_promotion_id'      => DiscountPromotion::factory()->create()->id,
            'discounted_price'           => 4000,
        ]);

        $promotion = DiscountPromotion::factory()->create([
            'type'      => DiscountTypeEnum::CART_CHECKOUT,
            'is_active' => true,
        ]);
        $promotion->rules()->create([
            'type'          => 'action',
            'handler'       => 'gift_product',
            'configuration' => ['product_delivery_option_id' => $giftOption->id],
        ]);
        DiscountCoupon::factory()->create([
            'discount_promotion_id' => $promotion->id,
            'code'                  => 'GIFTFULL',
        ]);

        $order = app(CreateOrderAction::class)->handle(new OrderCreateData(
            status: OrderStatusEnum::PENDING->value,
            customer_id: $user->id,
            items: [new OrderItemCreateData(
                product_delivery_option_id: $option->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                qty_ordered: 1,
            )],
            applied_coupon_code: 'GIFTFULL',
            admin_notes: null,
        ));

        $giftItem = $order->items->where('product_delivery_option_id', $giftOption->id)->first();

        expect($giftItem)->not->toBeNull()
            ->and($giftItem->product_discount_amount)->toBe(0)
            ->and($order->subtotal - $order->total_discount - $order->prepayment_remainder)->toBe($order->grand_total);
    });
});

function makeAdminBundleForEligibility(?int $capacity = null, bool $componentPublished = true): array
{
    $componentProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
    $component        = ProductDeliveryOption::factory()->create([
        'product_id' => $componentProduct->id,
        'price'      => 120000,
        'capacity'   => 10,
        'status'     => $componentPublished ? PublicationStatusEnum::PUBLISHED : PublicationStatusEnum::DRAFT,
    ]);
    $bundleProduct = Product::factory()->create([
        'productable_type' => ProductableEnum::BUNDLE->value,
        'productable_id'   => Bundle::factory()->create([
            'status'    => PublicationStatusEnum::PUBLISHED,
            'full_name' => 'Eligibility Bundle',
        ])->id,
        'name'   => 'Eligibility Bundle',
        'status' => PublicationStatusEnum::PUBLISHED,
    ]);
    $bundle = ProductDeliveryOption::factory()->create([
        'product_id'       => $bundleProduct->id,
        'name'             => 'Eligibility Bundle Option',
        'price'            => 100000,
        'capacity'         => $capacity,
        'fulfillment_type' => FulfillmentTypeEnum::COMPOSITE,
        'delivery_method'  => DeliveryMethodEnum::BUNDLE,
        'status'           => PublicationStatusEnum::PUBLISHED,
    ]);
    $bundle->bundleComponents()->attach([$component->id => ['allocation' => 100000]]);

    return [$bundle, $component];
}

function attemptAdminBundleOrder(ProductDeliveryOption $bundle, string $paymentType = 'full_payment', int $quantity = 1, ?int $version = 1): void
{
    app(CreateOrderAction::class)->handle(new OrderCreateData(
        status: OrderStatusEnum::PENDING->value,
        customer_id: User::factory()->create()->id,
        items: [new OrderItemCreateData(
            product_delivery_option_id: $bundle->id,
            payment_type: $paymentType,
            qty_ordered: $quantity,
            composition_version: $version,
        )],
    ));
}

describe('CreateOrderAction bundle eligibility', function (): void {
    it('rejects a bundle order when its composition version is stale', function (): void {
        [$bundle] = makeAdminBundleForEligibility();
        $bundle->update(['composition_version' => 2]);

        expect(fn () => attemptAdminBundleOrder($bundle))
            ->toThrow(ValidationException::class, __('messages.product.bundle_changed'));
        $this->assertDatabaseCount('orders', 0);
    });

    it('rejects a bundle order when requested quantity exceeds remaining capacity', function (): void {
        [$bundle] = makeAdminBundleForEligibility(capacity: 1);
        $bundle->update(['reserved_count' => 1]);

        expect(fn () => attemptAdminBundleOrder($bundle))
            ->toThrow(ValidationException::class, __('messages.order.insufficient_capacity', [
                'product'   => $bundle->name,
                'available' => 0,
            ]));
        $this->assertDatabaseCount('orders', 0);
    });

    it('rejects a bundle order when a component is unavailable', function (): void {
        [$bundle] = makeAdminBundleForEligibility(componentPublished: false);

        expect(fn () => attemptAdminBundleOrder($bundle))
            ->toThrow(ValidationException::class, __('messages.order.item_not_available', ['product' => $bundle->name]));
        $this->assertDatabaseCount('orders', 0);
    });

    it('rejects multiple quantities for a bundle order', function (): void {
        [$bundle] = makeAdminBundleForEligibility();

        expect(fn () => attemptAdminBundleOrder($bundle, quantity: 2))
            ->toThrow(ValidationException::class, __('messages.order.prepayment_not_available', ['product' => $bundle->name]));
        $this->assertDatabaseCount('orders', 0);
    });

    it('rejects prepayment for a bundle order', function (): void {
        [$bundle] = makeAdminBundleForEligibility();

        expect(fn () => attemptAdminBundleOrder($bundle, paymentType: OrderItemPaymentTypeEnum::PRE_PAYMENT->value))
            ->toThrow(ValidationException::class, __('messages.order.prepayment_not_available', ['product' => $bundle->name]));
        $this->assertDatabaseCount('orders', 0);
    });
});

describe('OrderFactory receipt totals', function (): void {
    it('derives the same receipt totals in both calculated states for a qty-2 deposit line', function (): void {
        $depositLine = [
            'price'        => 50000,
            'qty_ordered'  => 2,
            'total'        => 20000, // 2 × 10,000 deposit
            'payment_type' => OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
        ];
        $fullLine = [
            'price'           => 30000,
            'qty_ordered'     => 2,
            'discount_amount' => 5000,
            'total'           => 50000, // 2 × (30,000 − 5,000)
            'payment_type'    => OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
        ];

        $receiptColumns = static function (Order $order): array {
            $order->load('items');

            return $order->only([
                'subtotal',
                'discount_amount',
                'tax_amount',
                'grand_total',
                'prepayment_remainder',
                'total_item_count',
                'total_qty_ordered',
            ]);
        };

        $manual = Order::factory()
            ->withCalculatedTotals([$depositLine, $fullLine])
            ->create();
        $automated = Order::factory()
            ->has(OrderItem::factory()->count(2)->sequence($depositLine, $fullLine), 'items')
            ->withCalculatedTotalsAutomated()
            ->create();

        // The deposit bills its total once (20,000); the full line bills
        // (30,000 − 5,000) × 2 = 50,000. Catalogue is 160,000 and the deposit
        // remainder is 2 × 50,000 − 20,000 = 80,000.
        expect($receiptColumns($manual))->toBe($receiptColumns($automated))
            ->and($manual->subtotal)->toBe(160000)
            ->and($manual->prepayment_remainder)->toBe(80000)
            ->and($manual->grand_total)->toBe(70000)
            ->and(
                $manual->subtotal
                - $manual->total_discount
                - $manual->prepayment_remainder
                + $manual->tax_amount
            )->toBe($manual->grand_total);
    });
});

it('rejects a deposit line whose deposit is higher than the catalogue price', function (): void {
    $user    = User::factory()->create();
    $product = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

    $option = ProductDeliveryOption::factory()->create([
        'product_id'              => $product->id,
        'status'                  => PublicationStatusEnum::PUBLISHED,
        'capacity'                => 10,
        'price'                   => 50000,
        'prepayment_amount'       => 60000,
        'is_prepayment_available' => true,
    ]);

    $data = new OrderCreateData(
        status: OrderStatusEnum::PENDING->value,
        customer_id: $user->id,
        items: [
            new OrderItemCreateData(
                product_delivery_option_id: $option->id,
                payment_type: OrderItemPaymentTypeEnum::PRE_PAYMENT->value,
                qty_ordered: 1,
            ),
        ],
        applied_coupon_code: null,
        admin_notes: null,
    );

    expect(fn () => app(CreateOrderAction::class)->handle($data))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseMissing('orders', ['customer_id' => $user->id]);
});
