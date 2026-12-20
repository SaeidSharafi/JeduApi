<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Enums\MediaTagEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\ProductDeliveryOption;
use Spatie\LaravelData\Data;

final class ProductDeliveryOptionCardData extends Data
{
    public function __construct(
        public string $uuid,
        public string $slug,
        public ?string $name,
        public ?string $short_name,
        public ?string $short_description,
        public ?string $vendor,
        public ?string $term,
        public int $price,
        public ?int $prepayment_amount = null,
        public bool $is_prepayment_available = false,
        public ?ProductDeliveryOptionPriceData $price_data = null,
        public array $fulfillment_type = [],
        public array $delivery_method = [],
        public ?string $status = null,
        public ?string $productable_type = null,
        public ?array $cover = [],

    ) {}

    public static function fromModel(
        ProductDeliveryOption $deliveryOption,
        ?ProductDeliveryOptionPriceData $priceData = null,
    ): self {
        $product = $deliveryOption->product;
        $media   = $product->productable->getAllMedia();
        $cover   = self::getCoverMedia($media);

        return new self(
            uuid: $deliveryOption->uuid,
            slug: $product->slug,
            name: $product->name,
            short_name: $product->short_name,
            short_description: $product->short_description,
            vendor: $product->vendor?->name,
            term: $product->term?->name,
            price: $deliveryOption->price,
            prepayment_amount: $deliveryOption->is_prepayment_available ? $deliveryOption->prepayment_amount : null,
            is_prepayment_available: $deliveryOption->is_prepayment_available,
            price_data: $priceData,
            fulfillment_type: [
                'value' => $deliveryOption->fulfillment_type->value,
                'label' => $deliveryOption->fulfillment_type->translate(),
            ],
            delivery_method: [
                'value' => $deliveryOption->delivery_method->value,
                'label' => $deliveryOption->delivery_method->translate(),
            ],
            status: $product->status?->value,
            productable_type: $product->productable_type,
            cover: $cover
        );
    }

    /** @param array<string, mixed> $course */
    public static function fromHistorical(array $course): self
    {
        $deliveryMethod  = DeliveryMethodEnum::tryFrom((string) ($course['delivery_method'] ?? ''));
        $fulfillmentType = FulfillmentTypeEnum::tryFrom((string) ($course['fulfillment_type'] ?? ''));
        $uuid            = is_string($course['uuid'] ?? null) ? $course['uuid'] : '';

        return new self(
            uuid: $uuid,
            slug: $uuid,
            name: is_string($course['name'] ?? null) ? $course['name'] : null,
            short_name: is_string($course['short_name'] ?? null) ? $course['short_name'] : null,
            short_description: null,
            vendor: null,
            term: null,
            price: is_numeric($course['price'] ?? null) ? (int) $course['price'] : 0,
            fulfillment_type: [
                'value' => $fulfillmentType?->value       ?? (string) ($course['fulfillment_type'] ?? ''),
                'label' => $fulfillmentType?->translate() ?? (string) ($course['fulfillment_type'] ?? ''),
            ],
            delivery_method: [
                'value' => $deliveryMethod?->value       ?? (string) ($course['delivery_method'] ?? ''),
                'label' => $deliveryMethod?->translate() ?? (string) ($course['delivery_method'] ?? ''),
            ],
            productable_type: 'course',
            cover: null,
        );
    }

    private static function getCoverMedia(array $media): ?array
    {
        if (isset($media[MediaTagEnum::COVER->value])) {
            $cover = $media[MediaTagEnum::COVER->value][0] ?? null;

            return $cover
                ? [
                    'url'       => $cover['url'],
                    'thumbnail' => $cover['thumbnail'],
                    'alt'       => $cover['alt'],
                ]
                : null;
        }

        return null;
    }
}
