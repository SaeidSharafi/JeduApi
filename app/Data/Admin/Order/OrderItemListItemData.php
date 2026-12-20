<?php

declare(strict_types=1);

namespace App\Data\Admin\Order;

use App\Data\Admin\Product\ProductIdentityData;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Services\Enrollment\EnrollmentCourseResolver;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class OrderItemListItemData extends Data
{
    public function __construct(
        public int $id,
        public ?int $product_delivery_option_id,
        public int $discount_amount,
        public int $qty_ordered,
        public int $tax_amount,
        public string $name,
        public string $sku,
        public int $price,
        public int $total,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public OrderItemPaymentTypeEnum $payment_type,
        public ?int $prepayment_amount = null,
        public ?int $qty_refunded = null,
        public ?int $total_refunded = null,
        public ?int $bundle_purchase_id = null,
        /**
         * Which product and which option of it this line bought. `name` is the
         * product name as purchased and `sku` the option SKU; this block adds
         * the remaining catalog layers without widening the list row.
         */
        public ?ProductIdentityData $product_identity = null,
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
