<?php

declare(strict_types=1);

namespace App\Data\Shop\Student\Enrollment;

use App\Data\Shop\Product\ProductDeliveryOptionCardData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\ResolvedEnrollmentCourse;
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
    ) {}

    public static function forResolvedCourse(
        Enrollment $enrollment,
        ResolvedEnrollmentCourse $course,
    ): self {
        $data = self::factory()->withoutMagicalCreation()->from($enrollment);

        /** @var self $data */
        $data->product    = ProductDeliveryOptionCardData::fromResolvedCourse($course);
        $data->is_virtual = $course->deliveryMethod()?->isVirtual() ?? false;

        return $data;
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
