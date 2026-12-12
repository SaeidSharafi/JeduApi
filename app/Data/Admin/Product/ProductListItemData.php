<?php

declare(strict_types=1);

namespace App\Data\Admin\Product;

use App\Contracts\ProductableDataContract;
use App\Data\Admin\Term\TermListItemData;
use App\Data\Admin\Vendor\VendorShortListItemData;
use App\Data\Casts\ProductableCast;
use App\Data\Transformer\TranslatableEnumData;
use App\Enums\System\MorphTypeEnum;
use App\Models\Product;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class ProductListItemData extends Data
{
    public function __construct(
        public int $id,
        public bool $is_visible,
        public ?string $short_description,
        public ?string $short_name,
        public ?string $name,
        public bool $is_featured,
        public ?VendorShortListItemData $vendor,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public MorphTypeEnum $productable_type,
        #[WithCast(ProductableCast::class, short: true)]
        #[MapOutputName('productable_data')]
        public ?ProductableDataContract $productable,
        public ?TermListItemData $term,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public \App\Enums\Content\PublicationStatusEnum $status,
        public ?array $details_json,
        public int $review_required_count = 0,
        public bool $review_required = false,
        /**
         * Price and capacity live on the delivery options, not on the product,
         * so a list row would otherwise force staff into the option list.
         */
        public ?ProductStatsData $stats = null,
    ) {}

    public static function fromModel(Product $product): self
    {
        // Spatie dispatches any public static method starting with "from" to
        // custom creation, so plain self::from() would recurse into this method.
        $data = self::factory()->withoutMagicalCreation()->from($product);

        /** @var self $data */
        $data->stats = ProductStatsData::fromProduct($product);

        return $data;
    }
}
