<?php

declare(strict_types=1);

namespace App\Data\Shop\Student\Enrollment;

use App\Data\Shop\Product\ProductDeliveryOptionCardData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Models\OrderItem;
use App\Models\ProductDeliveryOption;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class EnrollmentData extends Data
{
    // #[Computed]
    // public ProductData $product;

    public function __construct(
        public string $uuid,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public EnrollmentStatusEnum $enrollment_status,
        #[WithCast(DateTimeInterfaceCast::class, 'Y-m-d')]
        public ?Verta $access_start_date,
        #[WithCast(DateTimeInterfaceCast::class, 'Y-m-d')]
        public ?Verta $access_end_date,
        public ?string $notes,
        public ?array $provisioning_data,
        public ?string $survey_completed_at,
        public ?ProductDeliveryOption $productDeliveryOption,
        public OrderItem $orderItem,
        public bool $is_virtual = false,
        public ?ProductDeliveryOptionCardData $product = null,
    ) {
        if ($productDeliveryOption === null) {
            $historicalCourse = $orderItem->product_data_snapshot_json['historical_course'] ?? [];
            if (is_array($this->provisioning_data['providers']['spotplayer']['data'] ?? null)) {
                unset(
                    $this->provisioning_data['providers']['spotplayer']['data']['license_id'],
                    $this->provisioning_data['providers']['spotplayer']['data']['license_key'],
                    $this->provisioning_data['providers']['spotplayer']['data']['player_url'],
                );
            }
            $this->product    = ProductDeliveryOptionCardData::fromHistorical($historicalCourse);
            $deliveryMethod   = DeliveryMethodEnum::tryFrom((string) ($historicalCourse['delivery_method'] ?? ''));
            $this->is_virtual = $deliveryMethod?->isVirtual() ?? false;

            return;
        }

        $this->product    = ProductDeliveryOptionCardData::fromModel($productDeliveryOption);
        $this->is_virtual = $productDeliveryOption->delivery_method->isVirtual();
    }

    protected function exceptProperties(): array
    {
        return [
            'productDeliveryOption',
            'orderItem',
            'survey_completed_at',
        ];
    }
}
