<?php

declare(strict_types=1);

use App\Data\Admin\Product\ProductStatsData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\ProductPrice;
use Tests\Support\Traits\AuthTestTrait;

mutates(ProductStatsData::class);

uses(AuthTestTrait::class);

describe('Product list stats', function (): void {
    it('exposes the price range and capacity of the published options', function (): void {
        $this->authorized_user([PermissionEnum::PRODUCT_VIEW_ANY->value]);

        $product = Product::factory()->create(['name' => 'کارگاه هندسه و توپولوژی - زمستان ۱۴۰۳']);

        ProductDeliveryOption::factory()->create([
            'product_id'     => $product->id,
            'price'          => 1_000_000,
            'capacity'       => 10,
            'enrolled_count' => 4,
            'status'         => PublicationStatusEnum::PUBLISHED->value,
        ]);
        ProductDeliveryOption::factory()->create([
            'product_id'     => $product->id,
            'price'          => 800_000,
            'capacity'       => 20,
            'enrolled_count' => 0,
            'status'         => PublicationStatusEnum::PUBLISHED->value,
        ]);
        // A draft option is not sellable and must not widen the figures.
        ProductDeliveryOption::factory()->create([
            'product_id'     => $product->id,
            'price'          => 100_000,
            'capacity'       => 1_000,
            'enrolled_count' => 1_000,
            'status'         => PublicationStatusEnum::DRAFT->value,
        ]);

        ProductPrice::query()->create([
            'product_id'          => $product->id,
            'min_price'           => 800_000,
            'min_original_price'  => 1_000_000,
            'max_price'           => 1_000_000,
            'max_original_price'  => 1_000_000,
            'has_discount'        => true,
            'has_featured_price'  => false,
            'has_prepayment'      => false,
            'discount_percentage' => 20,
        ]);

        $row = $this->getJson(route('api.v1.admin.products.index', ['filter[name]' => $product->name]))
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->json('data.data.0');

        expect($row['stats']['min_price'])->toBe(800_000)
            ->and($row['stats']['max_price'])->toBe(1_000_000)
            ->and($row['stats']['has_discount'])->toBeTrue()
            ->and($row['stats']['discount_percentage'])->toBe(20.0)
            ->and($row['stats']['options_count'])->toBe(2)
            ->and($row['stats']['capacity_total'])->toBe(30)
            ->and($row['stats']['capacity_used'])->toBe(4)
            ->and($row['stats']['capacity_utilization'])->toBe(round(4 / 30, 4))
            ->and($row['stats']['near_capacity'])->toBeFalse();
    });

    it('flags a nearly full product and reports no capacity as unlimited, not zero', function (): void {
        $this->authorized_user([PermissionEnum::PRODUCT_VIEW_ANY->value]);

        $full = Product::factory()->create(['name' => 'دوره پر‌شده نمونه']);
        ProductDeliveryOption::factory()->create([
            'product_id'     => $full->id,
            'price'          => 500_000,
            'capacity'       => 10,
            'enrolled_count' => 9,
            'status'         => PublicationStatusEnum::PUBLISHED->value,
        ]);

        $unlimited = Product::factory()->create(['name' => 'دوره بدون ظرفیت نمونه']);
        ProductDeliveryOption::factory()->create([
            'product_id'     => $unlimited->id,
            'price'          => 400_000,
            'capacity'       => null,
            'enrolled_count' => 0,
            'status'         => PublicationStatusEnum::PUBLISHED->value,
        ]);

        $rows = $this->getJson(route('api.v1.admin.products.index'))
            ->assertOk()
            ->json('data.data');

        $fullRow      = collect($rows)->firstWhere('id', $full->id);
        $unlimitedRow = collect($rows)->firstWhere('id', $unlimited->id);

        expect($fullRow['stats']['near_capacity'])->toBeTrue()
            ->and($fullRow['stats']['capacity_utilization'])->toBe(0.9)
            ->and($unlimitedRow['stats']['capacity_total'])->toBeNull()
            ->and($unlimitedRow['stats']['capacity_utilization'])->toBeNull()
            ->and($unlimitedRow['stats']['near_capacity'])->toBeFalse();
    });
});
