<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\WalletTransactionSourceableContract;
use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Order\RefundStatusEnum;
use App\Services\OrderIncrementIdService;
use App\Traits\HasAuditor;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Order extends Model implements WalletTransactionSourceableContract
{
    use HasAuditor;

    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable
        = [
            'increment_id',
            'status',
            'cancelled_at',
            'cancelled_reason',
            'customer_id',
            'customer_email',
            'customer_phone',
            'customer_first_name',
            'customer_last_name',
            'customer_snapshot_json',
            'total_item_count',
            'total_qty_ordered',
            'subtotal',
            'discount_amount',
            'tax_amount',
            'grand_total',
            'total_refunded',
            'prepayment_remainder',
            'currency_code',
            'applied_coupon_code',
            'applied_cart_discounts_json',
            'reward_intents_json',
            'admin_notes',
            'created_by',
        ];

    protected $with = ['payments'];

    /**
     * Generate a unique, sequential increment ID for a new order.
     *
     * Uses OrderIncrementIdService for configurable pattern generation
     * with proper transaction locking to prevent race conditions.
     */
    public static function generateIncrementId(): string
    {
        return app(OrderIncrementIdService::class)->generate();
    }

    /**
     * Cancel the order while recording the internal reason for the funnel.
     */
    public function markCancelled(OrderCancellationReasonEnum $reason): void
    {
        $this->status           = OrderStatusEnum::CANCELLED;
        $this->cancelled_at     = now();
        $this->cancelled_reason = $reason;
        $this->save();
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function standaloneItems(): HasMany
    {
        return $this->items()->whereNull('bundle_purchase_id');
    }

    /** @return HasMany<BundlePurchase, $this> */
    public function bundlePurchases(): HasMany
    {
        return $this->hasMany(BundlePurchase::class)->orderBy('id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasOne<Payment, $this>
     */
    public function firstPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->oldestOfMany();
    }

    /**
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'order_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'order_id');
    }

    /**
     * Every promotion this order used: a cart promotion that marked a line
     * down (`applied_cart_discounts_json`), one that only granted a reward
     * (`reward_intents_json`), or both — deduplicated, because a promotion can
     * do both at once.
     *
     * Usage rows and the completion counters are cumulative per promotion, so
     * reading only the price-discount log would leave a reward-only
     * promotion's caps and per-customer allowance permanently unconsumed.
     *
     * @return list<int>
     */
    public function usedPromotionIds(): array
    {
        return collect($this->applied_cart_discounts_json ?? [])
            ->pluck('promotion_id')
            ->merge(collect($this->reward_intents_json ?? [])->pluck('promotion_id'))
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Accessor to get the live payment status of the order.
     *
     * Refund status is driven by refund completeness, not by how much money
     * came back: an order whose every commercial line is refunded reports
     * `refunded` even when a deduction (`total_deduction`) makes the returned
     * money smaller than the paid money. Some refunded lines report
     * `partially_refunded`. The money facts live next to the badge —
     * `total_refunded` (returned), `total_deduction` (retained fee) and
     * `unrefunded_amount` (genuinely outstanding).
     *
     * A closed order (`OrderStatusEnum::closesPaymentAttempts()`) never reports
     * `pending`: nothing more can be collected. `cancelled` and `failed` both
     * close without money and therefore map to `cancelled` — the `failed`
     * status is about the order lifecycle, not about a customer who still owes
     * money. A `completed` order without money is a settled comp order and maps
     * to `paid`. A closed order that did receive money still uses the
     * paid/partially-paid ladder below.
     *
     * @return Attribute<string, never>
     */
    public function paymentStatus(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                $totalPaid     = $this->total_paid;
                $totalRefunded = (int) ($this->total_refunded ?? 0);

                // Refund completeness, not refunded money: a deduction makes
                // the returned money smaller than the paid money without
                // leaving anything to refund, so it must not downgrade a
                // finished refund to `partially_refunded`.
                if ($this->status === OrderStatusEnum::REFUNDED) {
                    return OrderPaymentStatusEnum::REFUNDED->value;
                }

                if ($totalRefunded > 0 || $this->status === OrderStatusEnum::PARTIALLY_REFUNDED) {
                    return OrderPaymentStatusEnum::PARTIALLY_REFUNDED->value;
                }

                // The two refund statuses returned above, so this branch only ever
                // sees completed, cancelled or failed.
                if ($this->status->closesPaymentAttempts() && $totalPaid <= 0) {
                    return $this->status === OrderStatusEnum::COMPLETED
                        ? OrderPaymentStatusEnum::PAID->value
                        : OrderPaymentStatusEnum::CANCELLED->value;
                }

                if ($this->grand_total <= 0) {
                    return OrderPaymentStatusEnum::PAID->value;
                }

                if ($totalPaid >= $this->grand_total) {
                    return OrderPaymentStatusEnum::PAID->value;
                }

                if ($totalPaid > 0) {
                    return OrderPaymentStatusEnum::PARTIALLY_PAID->value;
                }

                return OrderPaymentStatusEnum::PENDING->value;
            }
        );
    }

    protected function casts(): array
    {
        return [
            'customer_snapshot_json'        => 'array',
            'applied_cart_discounts_json'   => 'array',
            'reward_intents_json'           => 'array',
            'subtotal'                      => 'integer',
            'discount_amount'               => 'integer',
            'tax_amount'                    => 'integer',
            'grand_total'                   => 'integer',
            'status'                        => OrderStatusEnum::class,
            'cancelled_at'                  => 'datetime',
            'cancelled_reason'              => OrderCancellationReasonEnum::class,
            'created_at'                    => 'datetime',
            'updated_at'                    => 'datetime',
            'discount_usage_incremented_at' => 'datetime',
            'total_paid'                    => 'integer',
            'total_refunded'                => 'integer',
            'prepayment_remainder'          => 'integer',
        ];
    }

    /**
     * @return Attribute<int, never>
     */
    protected function totalPaid(): Attribute
    {
        return Attribute::make(
            get: function () {
                // Check if the attribute from our 'withSum' query exists.
                // The name laravel creates is {relation}_{function}_{column}
                if (isset($this->completed_payments_sum_amount)) {
                    // If it exists, just return the pre-calculated value. No new query is run.
                    return (int) $this->completed_payments_sum_amount;
                }

                // Fallback for when the sum wasn't eager-loaded (e.g., on a 'show' page).
                // This assumes the 'payments' relationship has already been loaded.
                return $this->payments->where('status', 'completed')->sum('amount');
            }
        );
    }

    /**
     * Accessor to get the amount the customer still owes the shop.
     *
     * This is the billable total minus completed payments, never the
     * pre-discount catalogue value: a discount is real money the customer no
     * longer owes. A prepayment order is billed only its deposit, so once that
     * deposit lands its balance_due is zero; the rest of the course value is
     * tracked separately by the `prepayment_remainder` column and settled
     * outside the e-shop.
     *
     * Closed orders owe nothing, regardless of what was billed — a completed
     * order is settled even when it was never charged.
     *
     * @return Attribute<int, never>
     */
    protected function balanceDue(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                if ($this->status->closesPaymentAttempts()) {
                    return 0;
                }

                return max(0, $this->grand_total - $this->total_paid);
            }
        );
    }

    /**
     * @return Attribute<int, never>
     */
    protected function netRevenue(): Attribute
    {
        return Attribute::make(
            get: fn (): int => $this->total_paid - (int) ($this->total_refunded ?? 0),
        );
    }

    /**
     * Fees the institute retained across this order's completed refunds.
     *
     * A deduction lowers the refunded money without changing the fact that the
     * order is fully refunded, so the retained amount is reported next to
     * `total_refunded` instead of being inferred from the gap between paid and
     * refunded money.
     *
     * @return Attribute<int, never>
     */
    protected function totalDeduction(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $refunds = $this->relationLoaded('refunds')
                    ? $this->refunds->where('status', RefundStatusEnum::COMPLETED)
                    : $this->refunds()->where('status', RefundStatusEnum::COMPLETED->value)->get();

                return (int) $refunds->sum('deduction_amount');
            },
        );
    }

    /**
     * The part of the payment that is genuinely still outstanding.
     *
     * `total_refunded` is the money actually returned and `total_deduction` the
     * fee the shop kept, so what remains unrefunded is the payment minus both.
     * A fully refunded order with a deduction reports zero here even though the
     * returned money is below the paid money.
     *
     * @return Attribute<int, never>
     */
    protected function unrefundedAmount(): Attribute
    {
        return Attribute::make(
            get: fn (): int => max(
                0,
                $this->total_paid - (int) ($this->total_refunded ?? 0) - $this->total_deduction,
            ),
        );
    }

    /**
     * Accessor to get total product-level discount (featured price + auto-promotions).
     * Sums product_discount_amount from all order items.
     *
     * @return Attribute<int, never>
     */
    protected function totalProductDiscount(): Attribute
    {
        return Attribute::make(
            get: fn (): int => (int) $this->items->sum('product_discount_amount'),
        );
    }

    /**
     * Accessor to get total cart-level discount (coupons).
     * This is an alias for discount_amount for clarity.
     *
     * @return Attribute<int, never>
     */
    protected function totalCartDiscount(): Attribute
    {
        return Attribute::make(
            get: fn (): int => $this->discount_amount,
        );
    }

    /**
     * Accessor to get total of all discounts (product + cart).
     *
     * @return Attribute<int, never>
     */
    protected function totalDiscount(): Attribute
    {
        return Attribute::make(
            get: fn (): int => $this->total_product_discount + $this->total_cart_discount,
        );
    }
}
