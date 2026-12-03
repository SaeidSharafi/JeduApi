<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Data\Shop\ProductPriceData;
use App\Enums\Content\PublicationStatusEnum;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ProductDeliveryOptionsBuilder
{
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

                $isAvailable       = self::isAvailable($option->available_from, $option->available_to);
                $remainingCapacity = $option->effectiveRemainingCapacity();
                $isPurchasable     = $isAvailable
                    && self::isAvailable($option->registration_start_date, $option->registration_end_date)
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
                $left->is_available ? 0 : 1,
                $left->sort_order,
                $left->price_data->current_price,
                $left->uuid,
            ] <=> [
                $right->is_available ? 0 : 1,
                $right->sort_order,
                $right->price_data->current_price,
                $right->uuid,
            ];
        })->values();
    }

    private static function isAvailable(null|Carbon|CarbonImmutable $availableFrom, null|Carbon|CarbonImmutable $availableTo): bool
    {
        if ($availableFrom === null && $availableTo === null) {
            return true;
        }

        if ($availableTo && $availableFrom === null) {
            return now()->lessThanOrEqualTo($availableTo);
        }

        if ($availableFrom && $availableTo === null) {
            return now()->greaterThanOrEqualTo($availableFrom);
        }

        return now()->between($availableFrom, $availableTo);
    }
}
