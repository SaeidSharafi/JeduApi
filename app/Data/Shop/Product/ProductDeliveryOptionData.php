<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\DeliveryOptionUnavailableReasonEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\ProductDeliveryOption;
use Carbon\CarbonImmutable;
use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

final class ProductDeliveryOptionData extends Data
{
    /**
     * @param  array{starts_at: ?string, venue: ?string, capacity: ?int, access_duration_days: ?int, includes: array<int, string>}  $details
     */
    public function __construct(
        public string $uuid,
        public string $sku,
        public ?string $name,
        public ?string $short_label,
        public int $sort_order,
        public bool $is_recommended,
        public ProductDeliveryOptionPriceData $price_data,
        #[WithTransformer(TranslatableEnumData::class)]
        public FulfillmentTypeEnum $fulfillment_type,
        #[WithTransformer(TranslatableEnumData::class)]
        public DeliveryMethodEnum $delivery_method,
        public bool $is_available,
        public bool $is_purchasable,
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d H:i:s')]
        public ?Verta $available_from,
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d H:i:s')]
        public ?Verta $available_to,
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d H:i:s')]
        public ?Verta $registration_start_date,
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d H:i:s')]
        public ?Verta $registration_end_date,
        public ?int $remaining_capacity,
        public ?DeliveryOptionUnavailableReasonEnum $unavailable_reason,
        public array $details,
    ) {}

    public static function fromModel(ProductDeliveryOption $deliveryOption, ProductDeliveryOptionPriceData $priceData): self
    {
        $isAvailable       = self::isWithinAvailabilityWindow($deliveryOption->available_from, $deliveryOption->available_to);
        $remainingCapacity = $deliveryOption->effectiveRemainingCapacity();
        $isPurchasable     = $isAvailable
            && self::isWithinAvailabilityWindow($deliveryOption->registration_start_date, $deliveryOption->registration_end_date)
            && ($remainingCapacity === null || $remainingCapacity > 0);

        return new self(
            uuid: $deliveryOption->uuid,
            sku: $deliveryOption->sku,
            name: $deliveryOption->name,
            short_label: $deliveryOption->short_label,
            sort_order: $deliveryOption->sort_order,
            is_recommended: $deliveryOption->is_recommended,
            price_data: $priceData,
            fulfillment_type: $deliveryOption->fulfillment_type,
            delivery_method: $deliveryOption->delivery_method,
            is_available: $isAvailable,
            is_purchasable: $isPurchasable,
            available_from: $deliveryOption->available_from ? verta($deliveryOption->available_from->toDateTime()) : null,
            available_to: $deliveryOption->available_to ? verta($deliveryOption->available_to->toDateTime()) : null,
            registration_start_date: $deliveryOption->registration_start_date ? verta($deliveryOption->registration_start_date->toDateTime()) : null,
            registration_end_date: $deliveryOption->registration_end_date ? verta($deliveryOption->registration_end_date->toDateTime()) : null,
            remaining_capacity: $remainingCapacity,
            unavailable_reason: self::unavailableReason($deliveryOption, $remainingCapacity),
            details: self::details($deliveryOption),
        );
    }

    public static function unavailableReason(ProductDeliveryOption $option, ?int $remainingCapacity): ?DeliveryOptionUnavailableReasonEnum
    {
        /**
         * Precedence: a capped option with no remaining seats is full, even if its
         * registration window is also outside its dates; otherwise check ended,
         * then not_started. A currently open option has no unavailable reason.
         */
        if ($remainingCapacity === 0) {
            return DeliveryOptionUnavailableReasonEnum::FULL;
        }

        if ($option->registration_end_date?->isBefore(now())) {
            return DeliveryOptionUnavailableReasonEnum::ENDED;
        }

        if ($option->registration_start_date?->isAfter(now())) {
            return DeliveryOptionUnavailableReasonEnum::NOT_STARTED;
        }

        return null;
    }

    /**
     * @return array{starts_at: ?string, venue: ?string, capacity: ?int, access_duration_days: ?int, includes: array<int, string>}
     */
    public static function details(ProductDeliveryOption $option): array
    {
        $storedStart = data_get($option->details_json, 'start_date');
        $eventStart  = $option->product?->event_start_at;
        $address     = data_get($option->details_json, 'address');
        $venue       = data_get($option->details_json, 'venue');
        $includes    = data_get($option->details_json, 'includes');

        return [
            'starts_at' => is_string($storedStart) && $storedStart !== ''
                ? Carbon::parse($storedStart)->format('Y-m-d')
                : $eventStart?->format('Y-m-d'),
            'venue'                => is_string($venue) && $venue !== '' ? $venue : (is_string($address) ? $address : null),
            'capacity'             => $option->capacity,
            'access_duration_days' => $option->access_days,
            'includes'             => is_array($includes) ? array_values(array_filter($includes, 'is_string')) : [],
        ];
    }

    public static function isWithinAvailabilityWindow(null|Carbon|CarbonImmutable $availableFrom, null|Carbon|CarbonImmutable $availableTo): bool
    {
        if ($availableFrom === null && $availableTo === null) {
            return true;
        }

        if ($availableTo !== null && $availableFrom === null) {
            return now()->lessThanOrEqualTo($availableTo);
        }

        if ($availableFrom !== null && $availableTo === null) {
            return now()->greaterThanOrEqualTo($availableFrom);
        }

        return now()->between($availableFrom, $availableTo);
    }
}
