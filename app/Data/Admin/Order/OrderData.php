<?php

declare(strict_types=1);

namespace App\Data\Admin\Order;

use App\Contracts\WalletTransactionSourceableDataContract;
use App\Data\Admin\Refund\OrderRefundData;
use App\Data\Admin\User\ShowUserData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Models\BundlePurchase;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class OrderData extends Data implements WalletTransactionSourceableDataContract
{
    public function __construct(
        public int $id,
        public string $increment_id,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public OrderStatusEnum $status,
        public int $customer_id,
        public string $customer_email,
        public string $customer_phone,
        public string $customer_first_name,
        public string $customer_last_name,
        public int $total_qty_ordered,
        public int $total_item_count,
        public int $subtotal,
        public int $discount_amount,
        public int $tax_amount,
        public int $grand_total,
        public int $total_paid,
        /**
         * Money actually returned to the customer.
         */
        public int $total_refunded,
        /**
         * Fees the shop retained across the order's completed refunds.
         */
        public int $total_deduction,
        /**
         * The part of the payment that is genuinely still outstanding:
         * `max(0, total_paid − total_refunded − total_deduction)`.
         */
        public int $unrefunded_amount,
        public int $balance_due,
        /**
         * The course value a prepayment order leaves outside the e-shop. It is
         * information, not debt: `balance_due` is zero once the deposit lands.
         */
        public int $prepayment_remainder,
        public int $total_product_discount,
        public int $total_cart_discount,
        public int $total_discount,
        public ?string $currency_code,
        public ?ShowUserData $customer,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public ?OrderPaymentStatusEnum $payment_status,
        public ?string $applied_coupon_code,
        public ?string $admin_notes,
        public ?Verta $created_at,
        public ?Verta $updated_at,
        public array $customer_snapshot,
        /**
         * Unified, ordered list of purchased lines: one entry per real Order Item
         * and one entry per Bundle Purchase. `type` discriminates the two, and
         * Bundle component lines are nested inside their Bundle entry only.
         *
         * @var list<array<string, mixed>>
         */
        public array $items,
        /**
         * Every refund recorded against a line of this order, newest first.
         *
         * @var Collection<int, OrderRefundData>
         */
        #[DataCollectionOf(OrderRefundData::class)]
        public Collection $refunds,
    ) {}

    public static function fromModel(Order $order): self
    {
        $order->loadMissing([
            'items.vendor',
            'items.enrollment',
            'items.productDeliveryOption.product.productable',
            'bundlePurchases.components.vendor',
            'bundlePurchases.components.enrollment',
            'refunds',
        ]);

        return new self(
            id: (int) $order->id,
            increment_id: $order->increment_id,
            status: $order->status,
            customer_id: (int) $order->customer_id,
            customer_email: $order->customer_email,
            customer_phone: $order->customer_phone,
            customer_first_name: $order->customer_first_name,
            customer_last_name: $order->customer_last_name,
            total_qty_ordered: (int) $order->total_qty_ordered,
            total_item_count: (int) $order->total_item_count,
            subtotal: $order->subtotal,
            discount_amount: $order->discount_amount,
            tax_amount: $order->tax_amount,
            grand_total: $order->grand_total,
            total_paid: $order->total_paid,
            total_refunded: (int) $order->total_refunded,
            total_deduction: $order->total_deduction,
            unrefunded_amount: $order->unrefunded_amount,
            balance_due: $order->balance_due,
            prepayment_remainder: $order->prepayment_remainder,
            total_product_discount: $order->total_product_discount,
            total_cart_discount: $order->total_cart_discount,
            total_discount: $order->total_discount,
            currency_code: $order->currency_code,
            customer: null,
            payment_status: OrderPaymentStatusEnum::from($order->payment_status),
            applied_coupon_code: $order->applied_coupon_code,
            admin_notes: $order->admin_notes,
            created_at: $order->created_at ? Verta::instance($order->created_at->toDateTime()) : null,
            updated_at: $order->updated_at ? Verta::instance($order->updated_at->toDateTime()) : null,
            customer_snapshot: $order->customer_snapshot_json ?? [],
            items: self::lineItems($order),
            refunds: $order->refunds
                ->sortByDesc('id')
                ->map(fn (Refund $refund): OrderRefundData => OrderRefundData::fromModel($refund))
                ->values(),
        );
    }

    /** @return list<array<string, mixed>> */
    private static function lineItems(Order $order): array
    {
        $lines = [];

        foreach ($order->items->whereNull('bundle_purchase_id') as $item) {
            /** @var OrderItem $item */
            $lines[] = ['key' => [$item->created_at, $item->id], 'line' => OrderItemData::from($item)];
        }

        foreach ($order->bundlePurchases as $purchase) {
            /** @var BundlePurchase $purchase */
            $lines[] = ['key' => [$purchase->created_at, $purchase->id], 'line' => BundlePurchaseData::from($purchase)];
        }

        usort($lines, fn (array $left, array $right): int => $left['key'] <=> $right['key']);

        return array_values(array_map(fn (array $entry): array => $entry['line']->toArray(), $lines));
    }
}
