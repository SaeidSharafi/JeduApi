<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist the receipt money contract on existing orders.
     *
     * `prepayment_remainder` becomes a real column so the order list and detail
     * payloads never have to lazy-load items to render it. It is immutable:
     * line prices, quantities and deposits do not change after creation.
     *
     * `orders.subtotal` used to be the "as-if-full-payment" value (after
     * product discounts), which double-counted the product discount against
     * `total_discount`. The receipt contract is the catalogue value before any
     * discount: standalone lines at `price × qty_ordered`, Bundle lines at
     * `bundle_purchases.base_value`. Every order whose product discount is
     * reconstructible is rebuilt from its lines — including the ones whose
     * receipt is zero. A zero is the honest value for an order without
     * commercial lines, and skipping those rows would leave a stale number
     * behind.
     *
     * Rows that predate the pricing snapshot have no
     * `pricing_metadata.discount_amount`, so their product-level discount can
     * never be rebuilt. Raising their subtotal to the catalogue value while
     * `total_product_discount` still reads 0 would break the receipt equation
     * (`subtotal − total_discount − remainder + tax = grand_total`); their
     * legacy subtotal already has that discount baked in, so it reconciles.
     * Those rows are left untouched on purpose.
     *
     * The cancel statement mirrors `CancelOrderAction` exactly instead of
     * closing lines on "no completed payment": a `pending` line on a
     * `cancelled`/`failed` order is closed only when that order never collected
     * its bill, i.e. `grand_total <= 0` or the sum of its completed payments is
     * still below `grand_total`. A partially paid order therefore closes its
     * lines just like the action does, while a fully paid order keeps its
     * pending deposit line open so the refund actions can still reach it.
     * This SQL cannot call the PHP owner of the receipt formula; it rebuilds
     * the same numbers directly from the lines.
     *
     * This migration has no `down()`: the column is additive, but the subtotal
     * rewrite cannot be reversed because the old value came from a pricing
     * model the application no longer computes. The schema step adds the
     * column only when it is missing, and every `UPDATE` is re-runnable — the
     * numbers are rebuilt from the order lines instead of being added to.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'prepayment_remainder')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->unsignedBigInteger('prepayment_remainder')
                    ->default(0)
                    ->comment('Course value of prepayment lines not covered by the deposit; settled outside the e-shop.');
            });
        }

        DB::statement(<<<'SQL'
            UPDATE orders o
            SET prepayment_remainder = COALESCE((
                SELECT SUM(GREATEST(0, oi.price * oi.qty_ordered - oi.total))
                FROM order_items oi
                WHERE oi.order_id = o.id
                  AND oi.payment_type = 'pre_payment'
                  AND oi.bundle_purchase_id IS NULL
            ), 0)
            SQL);

        // No "subtotal > 0" escape hatch: the receipt is rebuilt for every
        // order whose product discount is reconstructible, and 0 is the correct
        // subtotal when an order has no commercial lines. Pre-snapshot rows are
        // excluded (see the docblock) because their discount cannot be rebuilt.
        DB::statement(<<<'SQL'
            WITH receipt AS (
                SELECT o.id,
                       COALESCE(line.amount, 0) + COALESCE(bundle.amount, 0) AS subtotal
                FROM orders o
                LEFT JOIN (
                    SELECT order_id, SUM(price * qty_ordered) AS amount
                    FROM order_items
                    WHERE bundle_purchase_id IS NULL
                    GROUP BY order_id
                ) line ON line.order_id = o.id
                LEFT JOIN (
                    SELECT order_id, SUM(base_value) AS amount
                    FROM bundle_purchases
                    GROUP BY order_id
                ) bundle ON bundle.order_id = o.id
            )
            UPDATE orders o
            SET subtotal = receipt.subtotal
            FROM receipt
            WHERE o.id = receipt.id
              AND NOT EXISTS (
                  SELECT 1
                  FROM order_items oi
                  WHERE oi.order_id = o.id
                    AND (
                        oi.pricing_metadata IS NULL
                        OR NOT jsonb_exists(CAST(oi.pricing_metadata AS jsonb), 'discount_amount')
                    )
              )
            SQL);

        // Align historical closed orders with the cancellation contract: a
        // pending line on an order that never collected its bill is not still
        // waiting for anything. `CancelOrderAction` closes such lines for new
        // cancellations; this closes the rows that predate it. The predicate is
        // the action's `$billWasCollected` exactly — an order that paid its
        // bill in full keeps its pending lines so the refund actions can still
        // reach a paid deposit, while a partially paid one closes them.
        DB::statement(<<<'SQL'
            UPDATE order_items oi
            SET status = 'cancelled'
            FROM orders o
            WHERE oi.order_id = o.id
              AND oi.status = 'pending'
              AND o.status IN ('cancelled', 'failed')
              AND (
                  o.grand_total <= 0
                  OR COALESCE((
                      SELECT SUM(p.amount)
                      FROM payments p
                      WHERE p.order_id = o.id
                        AND p.status = 'completed'
                  ), 0) < o.grand_total
              )
            SQL);
    }
};
