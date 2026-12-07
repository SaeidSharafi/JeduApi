<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    protected $fillable
        = [
            'order_id',
            'bundle_purchase_id',
            'product_delivery_option_id',
            'vendor_id',
            'name',
            'sku',
            'product_data_snapshot_json',
            'qty_ordered',
            'price',
            'total',
            'payment_type',
            'prepayment_amount',
            'discount_amount',
            'tax_amount',
            'total_refunded',
            'qty_refunded',
            'applied_discount_details_json',
            'pricing_metadata',
            'status',
        ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<BundlePurchase, $this> */
    public function bundlePurchase(): BelongsTo
    {
        return $this->belongsTo(BundlePurchase::class);
    }

    /**
     * @return BelongsTo<Vendor, $this>
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * @return HasOne<Enrollment, $this>
     */
    public function enrollment(): HasOne
    {
        return $this->hasOne(Enrollment::class, 'order_item_id');
    }

    /**
     * @return BelongsTo<ProductDeliveryOption, $this>
     */
    public function productDeliveryOption(): BelongsTo
    {
        return $this->belongsTo(ProductDeliveryOption::class);
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'order_item_id');
    }

    protected function casts(): array
    {
        return [
            'product_data_snapshot_json'    => 'array',
            'applied_discount_details_json' => 'array',
            'pricing_metadata'              => 'array',
            'status'                        => OrderItemStatusEnum::class,
            'payment_type'                  => OrderItemPaymentTypeEnum::class,
            'created_at'                    => 'datetime',
            'updated_at'                    => 'datetime',
        ];
    }

    /**
     * Accessor to get original price before product-level discounts.
     *
     * @return Attribute<int, never>
     */
    protected function originalPrice(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                return $metadata['original_price'] ?? $this->price;
            },
        );
    }

    /**
     * Accessor to get the immutable PDO base value for this purchased line.
     *
     * @return Attribute<int, never>
     */
    protected function basePriceAmount(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                // Rows that predate the snapshot never carried a base value.
                // Their catalogue line value is still `price × qty_ordered`,
                // which is the basis every deduction policy expects.
                if (! array_key_exists('base_price_amount', $metadata)) {
                    return max(0, (int) $this->price * (int) $this->qty_ordered);
                }

                return max(0, (int) $metadata['base_price_amount']);
            },
        );
    }

    /**
     * Accessor to get the immutable amount paid for this purchased line.
     *
     * @return Attribute<int, never>
     */
    protected function paidAmount(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                // A row without the snapshot paid the line's captured total —
                // the amount it was billed for. An explicit 0 means nothing was
                // paid for the line and must stay 0, so absence is the only
                // signal that falls back.
                if (! array_key_exists('paid_amount', $metadata)) {
                    return max(0, (int) $this->total);
                }

                return max(0, (int) $metadata['paid_amount']);
            },
        );
    }

    /**
     * Accessor to get the complete immutable discount for this purchased line.
     *
     * @return Attribute<int, never>
     */
    protected function applicableDiscountAmount(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                return max(0, (int) ($metadata['total_discount_amount'] ?? 0));
            },
        );
    }

    /**
     * Accessor to get product-level discount amount from pricing_metadata.
     *
     * @return Attribute<int, never>
     */
    protected function productDiscountAmount(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                return ($metadata['discount_amount'] ?? 0) * $this->qty_ordered;
            },
        );
    }

    /**
     * Accessor to get the effective full-payment unit price captured at checkout.
     *
     * @return Attribute<int, never>
     */
    protected function currentPrice(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                return $this->price - ($metadata['discount_amount'] ?? 0);
            },
        );
    }

    /**
     * Accessor to expose whether the delivery option supports prepayment.
     *
     * @return Attribute<bool, never>
     */
    protected function isPrepaymentAvailable(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => (bool) $this->productDeliveryOption?->is_prepayment_available,
        );
    }

    /**
     * Accessor to get total discount (product + cart discounts combined).
     *
     * @return Attribute<int, never>
     */
    protected function totalDiscountAmount(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $metadata = $this->pricingMetadataArray();

                return (int) ($metadata['total_discount_amount'] ?? 0);
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function pricingMetadataArray(): array
    {
        $metadata = $this->pricing_metadata;

        return is_array($metadata) ? $metadata : [];
    }
}
