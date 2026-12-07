<?php

declare(strict_types=1);

use App\Actions\Admin\Order\CreateOrderAction;
use App\Data\Admin\Order\OrderCreateData;
use App\Data\Admin\Order\OrderItemCreateData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Order\DiscountTypeEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Bundle;
use App\Models\DiscountCoupon;
use App\Models\DiscountPromotion;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\ProductDeliveryOptionDiscountPrice;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

/**
 * @return array{order: Order, item: OrderItem}
 */
function makeOrderMoneyContractLine(User $user, array $orderAttributes, array $itemAttributes): array
{
    $order = Order::factory()->create([
        'customer_id'    => $user->id,
        'customer_email' => $user->email,
        ...$orderAttributes,
    ]);

    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        ...$itemAttributes,
    ]);

    return ['order' => $order, 'item' => $item];
}

/**
 * The receipt contract every order must satisfy:
 * subtotal − total_discount − prepayment_remainder + tax_amount === grand_total.
 */
function assertOrderMoneyContractEquation(Order $order): void
{
    expect(
        $order->subtotal
        - $order->total_discount
        - $order->prepayment_remainder
        + $order->tax_amount
    )->toBe($order->grand_total);
}

/**
 * Builds the Bundle exactly as checkout persists it: two component lines whose
 * catalogue prices total 200,000, sold together for 100,000.
 */
function makeOrderMoneyContractBundleOrder(User $user): Order
{
    $first = ProductDeliveryOption::factory()->create([
        'price'            => 120_000, 'capacity' => 2, 'is_featured' => false,
        'fulfillment_type' => FulfillmentTypeEnum::OFFLINE_SERVICE,
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'details_json'     => [],
    ]);
    $second = ProductDeliveryOption::factory()->create([
        'price'            => 80_000, 'capacity' => 2, 'is_featured' => false,
        'fulfillment_type' => FulfillmentTypeEnum::OFFLINE_SERVICE,
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'details_json'     => [],
    ]);
    $parent = ProductDeliveryOption::factory()->create([
        'product_id' => Product::factory()->create([
            'productable_type' => ProductableEnum::BUNDLE->value,
            'productable_id'   => Bundle::factory()->create([
                'status' => PublicationStatusEnum::PUBLISHED,
            ])->id,
            'name' => 'Money Contract Bundle',
        ])->id,
        'name'             => 'Money Contract Bundle Option',
        'sku'              => 'BUNDLE-MONEY-CONTRACT',
        'price'            => 100_000,
        'capacity'         => null,
        'fulfillment_type' => FulfillmentTypeEnum::COMPOSITE,
        'delivery_method'  => DeliveryMethodEnum::BUNDLE,
        'details_json'     => [],
    ]);
    $parent->bundleComponents()->attach([
        $first->id  => ['allocation' => 100_000],
        $second->id => ['allocation' => 0],
    ]);

    return app(CreateOrderAction::class)->handle(new OrderCreateData(
        status: OrderStatusEnum::PENDING->value,
        customer_id: $user->id,
        items: [
            new OrderItemCreateData(
                product_delivery_option_id: $parent->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
                composition_version: 1,
            ),
        ],
    ));
}

it('settles a discounted full-payment order and never reports the pre-discount value as a balance', function (): void {
    $user = User::factory()->create();

    ['order' => $order] = makeOrderMoneyContractLine(
        $user,
        [
            'status'      => OrderStatusEnum::COMPLETED->value,
            'subtotal'    => 16_000_000,
            'grand_total' => 8_000_000,
        ],
        [
            'payment_type'     => OrderItemPaymentTypeEnum::FULL_PAYMENT,
            'status'           => OrderItemStatusEnum::COMPLETED,
            'price'            => 16_000_000,
            'total'            => 8_000_000,
            'discount_amount'  => 0,
            'pricing_metadata' => [
                'original_price'          => 16_000_000,
                'base_price_amount'       => 16_000_000,
                'paid_amount'             => 8_000_000,
                'product_discount_amount' => 8_000_000,
                'cart_discount_amount'    => 0,
                'total_discount_amount'   => 8_000_000,
                'discount_amount'         => 8_000_000,
            ],
        ],
    );

    Payment::factory()->create([
        'order_id'    => $order->id,
        'customer_id' => $user->id,
        'amount'      => 8_000_000,
        'method'      => PaymentMethodEnum::MELLAT_GATEWAY,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.subtotal', 16_000_000)
        ->assertJsonPath('data.total_discount', 8_000_000)
        ->assertJsonPath('data.grand_total', 8_000_000)
        ->assertJsonPath('data.total_paid', 8_000_000)
        ->assertJsonPath('data.balance_due', 0)
        ->assertJsonPath('data.prepayment_remainder', 0)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::PAID->value);
});

it('treats a prepayment order as settled once the deposit lands and exposes the outside-shop remainder separately', function (): void {
    $user = User::factory()->create();

    ['order' => $order] = makeOrderMoneyContractLine(
        $user,
        [
            'status'               => OrderStatusEnum::COMPLETED->value,
            'subtotal'             => 100_000,
            'grand_total'          => 10_000,
            'prepayment_remainder' => 90_000,
        ],
        [
            'payment_type'      => OrderItemPaymentTypeEnum::PRE_PAYMENT,
            'status'            => OrderItemStatusEnum::COMPLETED,
            'price'             => 100_000,
            'total'             => 10_000,
            'prepayment_amount' => 10_000,
            'discount_amount'   => 0,
            'pricing_metadata'  => [
                'original_price'          => 100_000,
                'base_price_amount'       => 100_000,
                'paid_amount'             => 10_000,
                'product_discount_amount' => 0,
                'cart_discount_amount'    => 0,
                'total_discount_amount'   => 0,
                'discount_amount'         => 0,
            ],
        ],
    );

    Payment::factory()->create([
        'order_id'    => $order->id,
        'customer_id' => $user->id,
        'amount'      => 10_000,
        'method'      => PaymentMethodEnum::MELLAT_GATEWAY,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.subtotal', 100_000)
        ->assertJsonPath('data.grand_total', 10_000)
        ->assertJsonPath('data.total_paid', 10_000)
        ->assertJsonPath('data.balance_due', 0)
        ->assertJsonPath('data.prepayment_remainder', 90_000)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::PAID->value);
});

it('closes a cancelled order with no payment as cancelled and cancels its pending lines', function (): void {
    $user = User::factory()->create();

    ['order' => $order, 'item' => $item] = makeOrderMoneyContractLine(
        $user,
        [
            'status'      => OrderStatusEnum::PENDING->value,
            'subtotal'    => 16_000_000,
            'grand_total' => 8_000_000,
        ],
        [
            'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
            'status'       => OrderItemStatusEnum::PENDING,
        ],
    );

    $this->customer($user);

    postJson(route('api.v1.shop.student.orders.cancel', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.status.value', OrderStatusEnum::CANCELLED->value)
        ->assertJsonPath('data.balance_due', 0)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::CANCELLED->value)
        ->assertJsonPath('data.items.0.status.value', OrderItemStatusEnum::CANCELLED->value);

    expect($item->fresh()->status)->toBe(OrderItemStatusEnum::CANCELLED);
});

it('reports a refunded order as refunded with nothing left to pay', function (): void {
    $user = User::factory()->create();

    ['order' => $order] = makeOrderMoneyContractLine(
        $user,
        [
            'status'         => OrderStatusEnum::REFUNDED->value,
            'subtotal'       => 8_000_000,
            'grand_total'    => 8_000_000,
            'total_refunded' => 8_000_000,
        ],
        [
            'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
            'status'       => OrderItemStatusEnum::REFUNDED,
            'price'        => 8_000_000,
            'total'        => 8_000_000,
        ],
    );

    Payment::factory()->create([
        'order_id'    => $order->id,
        'customer_id' => $user->id,
        'amount'      => 8_000_000,
        'method'      => PaymentMethodEnum::MELLAT_GATEWAY,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.balance_due', 0)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::REFUNDED->value);
});

it('persists the bundle catalogue value and its discount so the receipt equation holds', function (): void {
    Queue::fake([ProvisionEnrollmentProviderJob::class]);

    $user  = User::factory()->create();
    $order = makeOrderMoneyContractBundleOrder($user);

    $purchase           = $order->bundlePurchases->sole();
    $componentBaseValue = (int) $purchase->components->sum('price');

    expect($componentBaseValue)->toBe(200_000)
        ->and($order->subtotal)->toBe($componentBaseValue)
        ->and($purchase->base_value)->toBe($componentBaseValue)
        ->and($order->discount_amount)->toBe(0)
        ->and($order->grand_total)->toBe(100_000)
        // The 100,000 Bundle discount lives on the component lines, so the
        // combined discount must include it or the receipt cannot balance.
        ->and($order->total_discount)->toBe(100_000);

    assertOrderMoneyContractEquation($order);

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.subtotal', 200_000)
        ->assertJsonPath('data.total_discount', 100_000)
        ->assertJsonPath('data.grand_total', 100_000)
        ->assertJsonPath('data.balance_due', 100_000)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::PENDING->value);
});

it('does not count the product discount of a gift line twice in the receipt', function (): void {
    Queue::fake([ProvisionEnrollmentProviderJob::class]);

    $user        = User::factory()->create();
    $product     = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);
    $giftProduct = Product::factory()->create(['status' => PublicationStatusEnum::PUBLISHED]);

    $option = ProductDeliveryOption::factory()->create([
        'product_id' => $product->id,
        'status'     => PublicationStatusEnum::PUBLISHED,
        'capacity'   => 20,
        'price'      => 50_000,
    ]);
    $giftOption = ProductDeliveryOption::factory()->create([
        'product_id' => $giftProduct->id,
        'status'     => PublicationStatusEnum::PUBLISHED,
        'capacity'   => 20,
        'price'      => 5_000,
    ]);

    // The gift product carries its own featured-price markdown. The gift is
    // already 100 % off at cart level, so this product discount must not be
    // subtracted a second time.
    ProductDeliveryOptionDiscountPrice::factory()->create([
        'product_delivery_option_id' => $giftOption->id,
        'discount_promotion_id'      => DiscountPromotion::factory()->create()->id,
        'discounted_price'           => 4_000,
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
        'code'                  => 'MONEYGIFT',
    ]);

    $order = app(CreateOrderAction::class)->handle(new OrderCreateData(
        status: OrderStatusEnum::PENDING->value,
        customer_id: $user->id,
        items: [
            new OrderItemCreateData(
                product_delivery_option_id: $option->id,
                payment_type: OrderItemPaymentTypeEnum::FULL_PAYMENT->value,
            ),
        ],
        applied_coupon_code: 'MONEYGIFT',
    ));

    $giftItem = $order->items->firstWhere('product_delivery_option_id', $giftOption->id);

    expect($giftItem)->not->toBeNull()
        ->and($giftItem->pricing_metadata['discount_amount'])->toBe(0)
        ->and($giftItem->product_discount_amount)->toBe(0)
        ->and($giftItem->total)->toBe(0)
        ->and($order->total_product_discount)->toBe(0)
        ->and($order->total_discount)->toBe(5_000)
        ->and($order->subtotal)->toBe(55_000)
        ->and($order->grand_total)->toBe(50_000);

    assertOrderMoneyContractEquation($order);

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.subtotal', 55_000)
        ->assertJsonPath('data.total_product_discount', 0)
        ->assertJsonPath('data.total_discount', 5_000)
        ->assertJsonPath('data.grand_total', 50_000)
        ->assertJsonPath('data.balance_due', 50_000);
});

it('closes a failed order with no money as cancelled with nothing left to pay', function (): void {
    $user = User::factory()->create();

    ['order' => $order] = makeOrderMoneyContractLine(
        $user,
        [
            'status'      => OrderStatusEnum::FAILED->value,
            'subtotal'    => 8_000_000,
            'grand_total' => 8_000_000,
        ],
        [
            'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
            'status'       => OrderItemStatusEnum::PENDING,
        ],
    );

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.status.value', OrderStatusEnum::FAILED->value)
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::CANCELLED->value)
        ->assertJsonPath('data.balance_due', 0);

    expect($order->fresh()->payment_status)->toBe(OrderPaymentStatusEnum::CANCELLED->value)
        ->and($order->fresh()->balance_due)->toBe(0);
});

it('reports a completed order that never collected money as paid and owing nothing', function (): void {
    $user = User::factory()->create();

    ['order' => $order] = makeOrderMoneyContractLine(
        $user,
        [
            'status'      => OrderStatusEnum::COMPLETED->value,
            'subtotal'    => 100_000,
            'grand_total' => 100_000,
        ],
        [
            'payment_type' => OrderItemPaymentTypeEnum::FULL_PAYMENT,
            'status'       => OrderItemStatusEnum::COMPLETED,
        ],
    );

    $this->customer($user);

    getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.payment_status.value', OrderPaymentStatusEnum::PAID->value)
        ->assertJsonPath('data.balance_due', 0);
});
