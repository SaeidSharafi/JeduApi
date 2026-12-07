<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Order\OrderItemPaymentTypeEnum;

/**
 * Single PHP owner of the receipt figures persisted on `orders`:
 *
 *     subtotal − total_discount − prepayment_remainder + tax_amount == grand_total
 *
 * `subtotal` is the catalogue value before any discount: standalone lines at
 * `price × qty_ordered` plus every Bundle Purchase's `base_value` (Σ component
 * `price`).
 * `prepayment_remainder` is the course value of the deposit lines the customer
 * settles outside the e-shop: Σ `max(0, price × qty_ordered − total)`.
 *
 * A Bundle Purchase's own Order Item is not part of the receipt lines: its
 * discount already lives on the component items, so counting the Bundle line
 * as well would double-count it. Callers pass only standalone lines.
 *
 * The backfill migration (`2026_12_07_164222_backfill_order_receipt_totals`)
 * keeps the same formula in SQL because a migration cannot call PHP; that is
 * the only other place it is allowed to live.
 */
final class OrderReceiptTotals
{
    /**
     * @param  iterable<array{price: int|string, qty_ordered: int|string}>  $lines  standalone order lines only
     * @param  iterable<int|string>  $bundleBaseValues  Σ component `price` per Bundle Purchase
     */
    public function subtotal(iterable $lines, iterable $bundleBaseValues): int
    {
        $subtotal = 0;

        foreach ($lines as $line) {
            $subtotal += (int) $line['price'] * (int) $line['qty_ordered'];
        }

        foreach ($bundleBaseValues as $bundleBaseValue) {
            $subtotal += (int) $bundleBaseValue;
        }

        return $subtotal;
    }

    /**
     * @param  iterable<array{
     *     price: int|string,
     *     qty_ordered: int|string,
     *     total: int|string,
     *     payment_type: OrderItemPaymentTypeEnum|string
     * }>  $lines
     */
    public function prepaymentRemainder(iterable $lines): int
    {
        $remainder = 0;

        foreach ($lines as $line) {
            if (! $this->isPrepayment($line['payment_type'])) {
                continue;
            }

            $remainder += max(0, (int) $line['price'] * (int) $line['qty_ordered'] - (int) $line['total']);
        }

        return $remainder;
    }

    private function isPrepayment(OrderItemPaymentTypeEnum|string $paymentType): bool
    {
        return $paymentType === OrderItemPaymentTypeEnum::PRE_PAYMENT
            || $paymentType === OrderItemPaymentTypeEnum::PRE_PAYMENT->value;
    }
}
