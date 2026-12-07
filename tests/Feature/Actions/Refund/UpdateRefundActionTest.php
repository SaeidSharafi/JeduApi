<?php

declare(strict_types=1);

use App\Actions\Admin\Refund\UpdateRefundAction;
use App\Data\Admin\Refund\RefundTransactionData;
use App\Data\Admin\Refund\RefundUpdateData;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\RefundStatusEnum;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\User;

describe('UpdateRefundAction', function (): void {
    it('updates a pending refund with deduction_amount', function (): void {
        $order = Order::factory()
            ->withCalculatedTotals([
                ['price' => 2000, 'total' => 2000],
            ])->state([
                'customer_id' => User::factory()->create()->id,
            ])
            ->create();
        $orderItem = $order->items()->first();
        $refund    = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);
        $data = new RefundUpdateData(
            deduction_amount: 500,
            deduction_percent: null,
            transaction_details: new RefundTransactionData(
                receiver_name: 'John Doe',
                card_number: '1234567812345678',
                iban_number: 'IR123456789012345678901234',
                tracking_code: 'TRACK123',
            ),
            admin_notes: 'Test note',
        );
        $action  = resolve(UpdateRefundAction::class);
        $updated = $action->handle($refund, $data);
        expect($updated->amount)->toBe(1500)
            ->and($updated->deduction_amount)->toBe(500)
            ->and($updated->transaction_details['receiver_name'])->toBe('John Doe')
            ->and($updated->admin_notes)->toBe('Test note');
    });

    it('updates a pending refund with deduction_percent', function (): void {

        $order = Order::factory()
            ->withCalculatedTotals([
                ['price' => 2000, 'total' => 2000],
            ])->state([
                'customer_id' => User::factory()->create()->id,
            ])
            ->create()
            ->fresh();
        $orderItem = $order->items()->first();

        $refund = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);

        $data = new RefundUpdateData(
            deduction_amount: null,
            deduction_percent: 25,
            transaction_details: new RefundTransactionData(
                receiver_name: 'Jane Doe',
                card_number: '8765432187654321',
                iban_number: 'IR987654321098765432109876',
                tracking_code: 'TRACK456',
            ),
            admin_notes: 'Percent note',
        );
        $action  = resolve(UpdateRefundAction::class);
        $updated = $action->handle($refund, $data);
        expect($updated->amount)->toBe(1500)
            ->and($updated->deduction_amount)->toBe(500)
            ->and($updated->transaction_details['receiver_name'])->toBe('Jane Doe')
            ->and($updated->admin_notes)->toBe('Percent note');
    });

    it('throws if refund is not pending', function (): void {
        $orderItem = OrderItem::factory()->create();
        $refund    = Refund::factory()->create([
            'order_item_id' => $orderItem->id,
            'status'        => RefundStatusEnum::COMPLETED,
        ]);
        $data = new RefundUpdateData(
            deduction_amount: 100,
            deduction_percent: null,
            transaction_details: new RefundTransactionData(
                receiver_name: 'John Doe',
                card_number: '1234567812345678',
                iban_number: 'IR123456789012345678901234',
                tracking_code: 'TRACK123',
            ),
            admin_notes: 'Should fail',
        );
        $action = resolve(UpdateRefundAction::class);
        expect(fn (): Refund => $action->handle($refund, $data))
            ->toThrow(Illuminate\Validation\ValidationException::class);
    });

    it('refund amount never goes below zero', function (): void {
        $order = Order::factory()->create([
            'grand_total'     => 10000,
            'subtotal'        => 10000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
        ]);
        $orderItem = OrderItem::factory()->create([
            'order_id'        => $order->id,
            'price'           => 1000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'qty_ordered'     => 1,
            'total'           => 1000,
        ]);
        $refund = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);
        $data = new RefundUpdateData(
            deduction_amount: 2000,
            deduction_percent: null,
            transaction_details: new RefundTransactionData(
                receiver_name: 'Zero Doe',
                card_number: '0000000000000000',
                iban_number: 'IR000000000000000000000000',
                tracking_code: 'ZERO',
            ),
            admin_notes: 'Zero test',
        );
        $action  = resolve(UpdateRefundAction::class);
        $updated = $action->handle($refund, $data);
        expect($updated->amount)->toBe(0)
            ->and($updated->deduction_amount)->toBe(1000);
    });

    it('uses fallback deduction amount as zero if both are null', function (): void {
        $order = Order::factory()->create([
            'grand_total'     => 10000,
            'subtotal'        => 10000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
        ]);
        $orderItem = OrderItem::factory()->create([
            'order_id'        => $order->id,
            'price'           => 1000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'qty_ordered'     => 1,
            'total'           => 1000,
        ]);
        $refund = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);
        $data = new RefundUpdateData(
            deduction_amount: null,
            deduction_percent: null,
            transaction_details: new RefundTransactionData(
                receiver_name: 'Fallback Doe',
                card_number: '1111111111111111',
                iban_number: 'IR111111111111111111111111',
                tracking_code: 'FALLBACK',
            ),
            admin_notes: 'Fallback test',
        );
        $action  = resolve(UpdateRefundAction::class);
        $updated = $action->handle($refund, $data);
        expect($updated->deduction_amount)->toBe(0)
            ->and($updated->amount)->toBe(1000);
    });

    it('bases the deduction on the catalogue price and caps the refund at the deposit paid', function (): void {
        $order = Order::factory()->create([
            'subtotal'    => 100000,
            'grand_total' => 10000,
        ]);
        $orderItem = OrderItem::factory()->create([
            'order_id'         => $order->id,
            'payment_type'     => OrderItemPaymentTypeEnum::PRE_PAYMENT,
            'price'            => 100000,
            'qty_ordered'      => 1,
            'discount_amount'  => 0,
            'tax_amount'       => 0,
            'total'            => 10000,
            'pricing_metadata' => [
                'base_price_amount' => 100000,
                'paid_amount'       => 10000,
            ],
        ]);
        $refund = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);

        $updated = resolve(UpdateRefundAction::class)->handle($refund, new RefundUpdateData(
            deduction_amount: null,
            deduction_percent: 5,
            transaction_details: new RefundTransactionData(
                receiver_name: 'Deposit Doe',
                card_number: '2222222222222222',
                iban_number: 'IR222222222222222222222222',
                tracking_code: 'DEPOSIT',
            ),
        ));

        // 5 % of the 100,000 catalogue price is 5,000, and the refund can
        // never pay out more than the 10,000 deposit the customer actually paid.
        expect($updated->deduction_amount)->toBe(5000)
            ->and($updated->amount)->toBe(5000);
    });

    it('falls back to the catalogue price and line total for a row without a pricing snapshot', function (): void {
        $order = Order::factory()->create([
            'subtotal'    => 50000,
            'grand_total' => 20000,
        ]);
        $orderItem = OrderItem::factory()->create([
            'order_id'         => $order->id,
            'price'            => 50000,
            'qty_ordered'      => 1,
            'discount_amount'  => 0,
            'tax_amount'       => 0,
            'total'            => 20000,
            'pricing_metadata' => [],
        ]);
        $refund = Refund::factory()->create([
            'order_item_id'    => $orderItem->id,
            'status'           => RefundStatusEnum::PENDING,
            'amount'           => 0,
            'deduction_amount' => 0,
        ]);

        $updated = resolve(UpdateRefundAction::class)->handle($refund, new RefundUpdateData(
            deduction_amount: 5000,
            deduction_percent: null,
            transaction_details: new RefundTransactionData(
                receiver_name: 'Legacy Doe',
                card_number: '3333333333333333',
                iban_number: 'IR333333333333333333333333',
                tracking_code: 'LEGACY',
            ),
        ));

        expect($updated->deduction_amount)->toBe(5000)
            ->and($updated->amount)->toBe(15000);
    });
});
