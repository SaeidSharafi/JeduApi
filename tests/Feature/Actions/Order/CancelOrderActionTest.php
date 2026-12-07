<?php

declare(strict_types=1);

use App\Actions\Admin\Refund\RefundOrderAction;
use App\Actions\Order\CancelOrderAction;
use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Models\Order;
use App\Models\OrderItem;

mutates(CancelOrderAction::class);

it('cancels the pending lines of an order that never collected its bill', function (): void {
    $order = Order::factory()->create([
        'status'      => OrderStatusEnum::PENDING,
        'grand_total' => 10000,
    ]);
    $item = OrderItem::factory()->create([
        'order_id'    => $order->id,
        'status'      => OrderItemStatusEnum::PENDING,
        'price'       => 10000,
        'qty_ordered' => 1,
        'total'       => 10000,
    ]);

    resolve(CancelOrderAction::class)->handle($order, OrderCancellationReasonEnum::ADMIN);

    expect($item->fresh()->status)->toBe(OrderItemStatusEnum::CANCELLED)
        ->and($order->fresh()->status)->toBe(OrderStatusEnum::CANCELLED);
});

it('keeps a paid deposit line pending so it can still be refunded', function (): void {
    $order = Order::factory()->create([
        'status'      => OrderStatusEnum::PENDING,
        'grand_total' => 10000,
    ]);
    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 10000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);
    $item = OrderItem::factory()->create([
        'order_id'         => $order->id,
        'status'           => OrderItemStatusEnum::PENDING,
        'payment_type'     => 'pre_payment',
        'price'            => 100000,
        'qty_ordered'      => 1,
        'total'            => 10000,
        'pricing_metadata' => ['base_price_amount' => 100000, 'paid_amount' => 10000],
    ]);

    resolve(CancelOrderAction::class)->handle($order, OrderCancellationReasonEnum::ADMIN);

    // Cancelling must not close the line the refund actions need to reach: the
    // customer paid a 10,000 deposit against a 100,000 course. `PENDING` is the
    // only status `RefundOrderAction` still discovers (it skips CANCELLED and
    // REFUNDED lines), so this line stays refundable.
    expect($item->fresh()->status)->toBe(OrderItemStatusEnum::PENDING)
        ->and($order->fresh()->status)->toBe(OrderStatusEnum::CANCELLED);

    // The next stage is the refund: the planner must still discover this line
    // as a refundable unit. Discovery skips cancelled/refunded lines, so this
    // is the handoff the status alone does not prove.
    $preview = resolve(RefundOrderAction::class)->preview($order->fresh(), 0, null);

    expect($preview->paid_value)->toBe(10000)
        ->and($preview->refund_amount)->toBe(10000);
});

it('closes the pending line when the bill was only partially collected', function (): void {
    $order = Order::factory()->create([
        'status'      => OrderStatusEnum::PENDING,
        'grand_total' => 10000,
    ]);
    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 4000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);
    $item = OrderItem::factory()->create([
        'order_id'         => $order->id,
        'status'           => OrderItemStatusEnum::PENDING,
        'payment_type'     => 'pre_payment',
        'price'            => 100000,
        'qty_ordered'      => 1,
        'total'            => 10000,
        'pricing_metadata' => ['base_price_amount' => 100000, 'paid_amount' => 10000],
    ]);

    resolve(CancelOrderAction::class)->handle($order, OrderCancellationReasonEnum::ADMIN);

    // The gate is "collected its whole bill" (`sum(completed) >= grand_total`),
    // not "took some money": a partially paid order never settled its bill, so
    // its line closes exactly like an unpaid one.
    expect($item->fresh()->status)->toBe(OrderItemStatusEnum::CANCELLED)
        ->and($order->fresh()->status)->toBe(OrderStatusEnum::CANCELLED);
});
