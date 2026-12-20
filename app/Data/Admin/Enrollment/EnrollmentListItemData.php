<?php

declare(strict_types=1);

namespace App\Data\Admin\Enrollment;

use App\Data\Admin\Order\OrderListItemData;
use App\Data\Admin\Product\ProductIdentityData;
use App\Data\Admin\ProductDeliveryOption\ProductDeliveryOptionShowData;
use App\Data\Admin\User\ShowUserData;
use App\Data\Transformer\AdvancedDateTimeInterfaceTransformer;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class EnrollmentListItemData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public EnrollmentStatusEnum $enrollment_status,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public ?EnrollmentRevocationStatusEnum $revocation_status,
        #[WithTransformer(AdvancedDateTimeInterfaceTransformer::class, format: 'Y-m-d')]
        public ?Verta $access_start_date,
        #[WithTransformer(AdvancedDateTimeInterfaceTransformer::class, format: 'Y-m-d')]
        public ?Verta $access_end_date,
        public ?Verta $created_at,
        public ProvisioningSummaryData $provisioning_summary,
        public OrderListItemData $order,
        public ShowUserData $customer,
        public ?ProductDeliveryOptionShowData $productDeliveryOption,
        /**
         * Product / option / productable identity resolved server-side, so the
         * panel never depends on each productable's own DTO shape (a digital
         * asset, for example, exposes `short_name` but no `full_name`).
         */
        public ?ProductIdentityData $product_identity = null,
    ) {}

    public static function fromModel(Enrollment $enrollment): self
    {
        // Spatie dispatches any public static method starting with "from" to
        // custom creation, so plain self::from() would recurse into this method.
        $data = self::factory()->withoutMagicalCreation()->from($enrollment);

        /** @var self $data */
        $historicalCourse       = $enrollment->historicalCourse();
        $data->product_identity = $historicalCourse !== null
            ? ProductIdentityData::fromHistoricalCourse($historicalCourse)
            : ProductIdentityData::fromDeliveryOption($enrollment->productDeliveryOption);

        return $data;
    }
}
