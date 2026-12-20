<?php

declare(strict_types=1);

namespace App\Data\Admin\Order;

use App\Data\Admin\Product\ProductIdentityData;
use App\Data\Admin\Vendor\ShowVendorData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Services\Enrollment\EnrollmentCourseResolver;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

/**
 * One real Order Item line. `type` discriminates it from a Bundle grouping entry
 * in the unified order `items` list.
 */
final class OrderItemData extends Data
{
    public function __construct(
        public int $id,
        public int $Order_id,
        public ?int $product_delivery_option_id,
        public int $discount_amount,
        public int $qty_ordered,
        public int $tax_amount,
        public string $name,
        public string $sku,
        public int $price,
        public int $total,
        public int $original_price,
        public int $base_price_amount,
        public int $paid_amount,
        public int $product_discount_amount,
        public int $total_discount_amount,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public OrderItemPaymentTypeEnum $payment_type,
        public ?int $prepayment_amount,
        public ?int $qty_refunded,
        public ?int $total_refunded,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public OrderItemStatusEnum $status,
        #[MapOutputName('product_snapshot')]
        public array $product_data_snapshot_json,
        public ?int $bundle_purchase_id = null,
        public string $type = 'product',
        /**
         * Product / option / productable identity, resolved server-side so the
         * panel never has to read `product_snapshot` — snapshots exist in two
         * shapes (legacy flat and ProductDeliveryOptionShowData).
         */
        public ?ProductIdentityData $product_identity = null,
        public ?ShowVendorData $vendor = null,
    ) {}

    public static function fromOrderItem(OrderItem $item): self
    {
        // Spatie dispatches any public static method starting with "from" to
        // custom creation, so plain self::from() would recurse into this method.
        $data       = self::factory()->withoutMagicalCreation()->from($item);
        $enrollment = $item->enrollment;
        $course     = $enrollment instanceof Enrollment
            ? app(EnrollmentCourseResolver::class)->resolve($enrollment)
            : null;

        /** @var self $data */
        $data->product_identity = $course !== null
            ? ProductIdentityData::fromResolvedCourse($course, usePurchaseLine: true)
            : ProductIdentityData::fromOrderItem($item);

        return $data;
    }
}
