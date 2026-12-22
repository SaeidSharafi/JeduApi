<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\ResolvedEnrollmentCourse;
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
        public ?array $category = null,

    ) {}

    public static function fromModel(
        ProductDeliveryOption $deliveryOption,
        ?ProductDeliveryOptionPriceData $priceData = null,
    ): self {
        return self::fromResolvedCourse(ResolvedEnrollmentCourse::fromDeliveryOption($deliveryOption), $priceData);
    }

    public static function fromResolvedCourse(
        ResolvedEnrollmentCourse $course,
        ?ProductDeliveryOptionPriceData $priceData = null,
    ): self {
        $fulfillmentType = $course->fulfillmentType();
        $deliveryMethod  = $course->deliveryMethod();

        return new self(
            uuid: $course->courseUuid()  ?? '',
            slug: $course->productSlug() ?? '',
            name: $course->productName(),
            short_name: $course->shortName(),
            short_description: $course->shortDescription(),
            vendor: $course->vendorName(),
            term: $course->termName(),
            price: $course->price(),
            prepayment_amount: $course->prepaymentAmount(),
            is_prepayment_available: $course->isPrepaymentAvailable(),
            price_data: $priceData,
            fulfillment_type: $fulfillmentType instanceof FulfillmentTypeEnum ? [
                'value' => $fulfillmentType->value,
                'label' => $fulfillmentType->translate(),
            ] : [],
            delivery_method: $deliveryMethod instanceof DeliveryMethodEnum ? [
                'value' => $deliveryMethod->value,
                'label' => $deliveryMethod->translate(),
            ] : [],
            status: $course->status(),
            productable_type: $course->productableType()?->value,
            cover: $course->cover(),
            category: $course->category(),
        );
    }
}
