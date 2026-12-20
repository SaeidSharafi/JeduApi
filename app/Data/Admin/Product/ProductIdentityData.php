<?php

declare(strict_types=1);

namespace App\Data\Admin\Product;

use App\Data\Transformer\TranslatableEnumData;
use App\Enums\System\MorphTypeEnum;
use App\Models\OrderItem;
use App\Models\ProductDeliveryOption;
use App\Services\Enrollment\ResolvedEnrollmentCourse;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

/**
 * The catalog layers behind one purchased line, collapsed into the handful of
 * fields a staff list needs: which product, which option of it, and which
 * productable that product wraps.
 *
 * A product delivery option name describes delivery ("دسترسی آنلاین…"), so on
 * its own it cannot tell staff which purchase a row belongs to — one product
 * commonly has several near-identical option names. The product name is the
 * label staff actually recognise, so it leads.
 */
final class ProductIdentityData extends Data
{
    public function __construct(
        public ?int $product_id,
        public ?string $product_name,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public ?MorphTypeEnum $productable_type,
        public ?string $productable_name,
        public ?int $productable_id,
        public ?int $product_delivery_option_id,
        public ?string $product_delivery_option_name,
        public ?string $product_delivery_option_sku,
    ) {}

    /**
     * Identity of a live catalog option — the shape enrollments and any
     * still-attached order line can use.
     */
    public static function fromDeliveryOption(?ProductDeliveryOption $option): ?self
    {
        if (! $option instanceof ProductDeliveryOption) {
            return null;
        }

        $product = $option->product;

        return new self(
            product_id: $product?->id,
            product_name: $product?->name,
            productable_type: MorphTypeEnum::tryFrom((string) $product?->productable_type),
            productable_name: $product?->productable?->full_name,
            productable_id: $product?->productable_id,
            product_delivery_option_id: $option->id,
            product_delivery_option_name: $option->name,
            product_delivery_option_sku: $option->sku,
        );
    }

    /**
     * Identity of a purchased line. The line's own `name` and `sku` are the
     * immutable purchase record, so they win; the live catalog fills in what
     * the line never stored, and the snapshot covers a deleted option.
     */
    public static function fromOrderItem(OrderItem $item): self
    {
        $option   = $item->productDeliveryOption;
        $snapshot = is_array($item->product_data_snapshot_json) ? $item->product_data_snapshot_json : [];
        $live     = self::fromDeliveryOption($option);

        return new self(
            product_id: $live?->product_id,
            product_name: self::firstNonEmpty($item->name, $live?->product_name),
            productable_type: $live?->productable_type ?? self::snapshotProductableType($snapshot),
            productable_name: $live?->productable_name
                                                                          ?? self::snapshotString($snapshot, 'product.product_data.full_name', 'product_data.full_name'),
            productable_id: $live?->productable_id                        ?? self::snapshotInt($snapshot, 'product.product_data.id', 'product_data.id'),
            product_delivery_option_id: $item->product_delivery_option_id ?? $live?->product_delivery_option_id,
            product_delivery_option_name: self::snapshotString($snapshot, 'pdo_name', 'name')
                ?? $live?->product_delivery_option_name,
            product_delivery_option_sku: self::firstNonEmpty($item->sku, $live?->product_delivery_option_sku),
        );
    }

    public static function fromResolvedCourse(
        ResolvedEnrollmentCourse $course,
        bool $usePurchaseLine = false,
    ): self {
        $productableType = $course->productableType();

        return new self(
            product_id: $course->productId(),
            product_name: $usePurchaseLine ? $course->purchaseName() : $course->productName(),
            productable_type: $productableType !== null
                ? MorphTypeEnum::tryFrom($productableType->value)
                : null,
            productable_name: $course->productableName(),
            productable_id: $course->productableId(),
            product_delivery_option_id: $course->deliveryOptionId(),
            product_delivery_option_name: $usePurchaseLine
                ? $course->purchaseDeliveryOptionName()
                : $course->deliveryOptionName(),
            product_delivery_option_sku: $usePurchaseLine
                ? $course->purchaseSku()
                : $course->deliveryOptionSku(),
        );
    }

    private static function firstNonEmpty(?string ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Order item snapshots exist in two shapes: a flat legacy one
     * (`product_type: "Course"`) and the current ProductDeliveryOptionShowData
     * one (`product.product_type: {value: "course"}`).
     *
     * @param  array<string, mixed>  $snapshot
     */
    private static function snapshotProductableType(array $snapshot): ?MorphTypeEnum
    {
        $raw = self::snapshotValue($snapshot, 'product.product_type')
            ?? self::snapshotValue($snapshot, 'product_type');

        if (is_array($raw)) {
            $raw = $raw['value'] ?? null;
        }

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return MorphTypeEnum::tryFrom(mb_strtolower($raw));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private static function snapshotInt(array $snapshot, string ...$paths): ?int
    {
        foreach ($paths as $path) {
            $value = self::snapshotValue($snapshot, $path);

            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private static function snapshotString(array $snapshot, string ...$paths): ?string
    {
        foreach ($paths as $path) {
            $value = self::snapshotValue($snapshot, $path);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private static function snapshotValue(array $snapshot, string $path): mixed
    {
        $value = $snapshot;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }
}
