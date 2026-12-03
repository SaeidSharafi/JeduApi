<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Data\Shop\ProductPriceData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\DeliveryOptionUnavailableReasonEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\Product;
use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Collection;

/**
 * Builds the published delivery-option payloads for a product detail response.
 *
 * @phpstan-type ProductDeliveryOptionPayload array{uuid: string, sku: string, name: ?string, short_label: ?string, sort_order: int, is_recommended: bool, price_data: ProductDeliveryOptionPriceData, fulfillment_type: FulfillmentTypeEnum, delivery_method: DeliveryMethodEnum, is_available: bool, is_purchasable: bool, available_from: ?Verta, available_to: ?Verta, registration_start_date: ?Verta, registration_end_date: ?Verta, remaining_capacity: ?int, unavailable_reason: ?DeliveryOptionUnavailableReasonEnum, details: array{starts_at: ?string, venue: ?string, capacity: ?int, access_duration_days: ?int, includes: array<int, string>}}
 */
final class ProductDeliveryOptionsBuilder
{
    /**
     * Build the ordered delivery options used by a product detail response.
     *
     * @return Collection<int, ProductDeliveryOptionData>|null
     */
    public static function build(Product $product, ProductPriceData $priceData, bool $useModelFactory = false): ?Collection
    {
        if ($product->productDeliveryOptions->isEmpty() || $priceData->prices === null) {
            return null;
        }

        $options = $priceData->prices
            ->filter(function (ProductDeliveryOptionPriceData $price) use ($product): bool {
                $option = $product->productDeliveryOptions->firstWhere('uuid', $price->uuid);

                return $option !== null && $option->status === PublicationStatusEnum::PUBLISHED;
            })
            ->map(function (ProductDeliveryOptionPriceData $price) use ($product, $useModelFactory): ProductDeliveryOptionData {
                $option = $product->productDeliveryOptions->firstWhere('uuid', $price->uuid);
                $option->setRelation('product', $product);

                if ($useModelFactory) {
                    return ProductDeliveryOptionData::fromModel($option, $price);
                }

                $isAvailable       = ProductDeliveryOptionData::isWithinAvailabilityWindow($option->available_from, $option->available_to);
                $remainingCapacity = $option->effectiveRemainingCapacity();
                $isPurchasable     = $isAvailable
                    && ProductDeliveryOptionData::isWithinAvailabilityWindow($option->registration_start_date, $option->registration_end_date)
                    && ($remainingCapacity === null || $remainingCapacity > 0);

                return ProductDeliveryOptionData::from([
                    'uuid'                    => $option->uuid,
                    'sku'                     => $option->sku,
                    'name'                    => $option->name,
                    'short_label'             => $option->short_label,
                    'sort_order'              => $option->sort_order,
                    'is_recommended'          => $option->is_recommended,
                    'price_data'              => $price,
                    'fulfillment_type'        => $option->fulfillment_type,
                    'delivery_method'         => $option->delivery_method,
                    'is_available'            => $isAvailable,
                    'is_purchasable'          => $isPurchasable,
                    'available_from'          => $option->available_from,
                    'available_to'            => $option->available_to,
                    'registration_start_date' => $option->registration_start_date,
                    'registration_end_date'   => $option->registration_end_date,
                    'remaining_capacity'      => $remainingCapacity,
                    'unavailable_reason'      => ProductDeliveryOptionData::unavailableReason($option, $remainingCapacity),
                    'details'                 => ProductDeliveryOptionData::details($option),
                ]);
            });

        return $options->sort(function (ProductDeliveryOptionData $left, ProductDeliveryOptionData $right): int {
            return [
                $left->unavailable_reason === null ? 0 : 1,
                $left->sort_order,
                $left->price_data->current_price,
                $left->uuid,
            ] <=> [
                $right->unavailable_reason === null ? 0 : 1,
                $right->sort_order,
                $right->price_data->current_price,
                $right->uuid,
            ];
        })->values();
    }
}
