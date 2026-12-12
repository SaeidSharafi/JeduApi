<?php

declare(strict_types=1);

namespace App\Data\Admin\Product;

use App\Models\Product;
use Spatie\LaravelData\Data;

/**
 * The commercial figures a product list needs but only the delivery options
 * hold: what it sells for and how full its capacity is.
 *
 * Both aggregate the product's *published* options:
 * - price comes from `product_prices`, the same "cheapest buyable price" the
 *   storefront shows, so a null means the product has no priced option;
 * - capacity sums the published options. A null total means no option declares
 *   a capacity (unlimited), which is not the same as zero.
 */
final class ProductStatsData extends Data
{
    public function __construct(
        public ?int $min_price,
        public ?int $max_price,
        public bool $has_discount,
        public ?float $discount_percentage,
        public int $options_count,
        public ?int $capacity_total,
        public int $capacity_used,
        public ?float $capacity_utilization,
        public bool $near_capacity,
    ) {}

    /**
     * Returns null when the caller did not select the option aggregates — the
     * related-products endpoint shares `ProductListItemData` but never loads
     * them, and reading a missing attribute throws under strict Eloquent.
     */
    public static function fromProduct(Product $product): ?self
    {
        $attributes = $product->getAttributes();

        if (! array_key_exists('capacity_total', $attributes)) {
            return null;
        }

        $price = $product->productPrice;

        $capacityTotal = $attributes['capacity_total'] === null ? null : (int) $attributes['capacity_total'];
        $capacityUsed  = (int) ($attributes['capacity_used'] ?? 0);

        $utilization = $capacityTotal !== null && $capacityTotal > 0
            ? round($capacityUsed / $capacityTotal, 4)
            : null;

        $threshold = (float) config('products.availability.capacity_threshold', 0.8);

        return new self(
            min_price: $price?->min_price === null ? null : (int) $price->min_price,
            max_price: $price?->max_price === null ? null : (int) $price->max_price,
            has_discount: (bool) ($price?->has_discount ?? false),
            discount_percentage: $price?->discount_percentage === null ? null : (float) $price->discount_percentage,
            options_count: (int) ($attributes['published_options_count'] ?? 0),
            capacity_total: $capacityTotal,
            capacity_used: $capacityUsed,
            capacity_utilization: $utilization,
            near_capacity: $utilization !== null && $utilization >= $threshold,
        );
    }
}
