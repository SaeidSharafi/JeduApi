<?php

declare(strict_types=1);

use App\Data\Shop\Product\ProductDeliveryOptionsBuilder;
use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Data\Shop\ProductPriceData;
use App\Enums\Content\PublicationStatusEnum;
use App\Models\Product;
use App\Models\ProductDeliveryOption;

it('orders available options then sort order, displayed price, and uuid', function (): void {
    $product = Product::factory()->create();

    $makeOption = function (string $uuid, int $order, bool $available, int $price) use ($product): ProductDeliveryOption {
        $option = ProductDeliveryOption::factory()->create([
            'product_id'     => $product->id,
            'status'         => PublicationStatusEnum::PUBLISHED,
            'available_from' => $available ? null : now()->addDay(),
            'sort_order'     => $order,
        ]);
        $option->forceFill(['uuid' => $uuid])->saveQuietly();

        return $option;
    };

    $unavailable        = $makeOption('00000000-0000-7000-8000-000000000001', 0, false, 1);
    $priceHighUuidEarly = $makeOption('00000000-0000-7000-8000-000000000004', 1, true, 500);
    $priceLow           = $makeOption('00000000-0000-7000-8000-000000000003', 1, true, 100);
    $priceTieUuidEarly  = $makeOption('00000000-0000-7000-8000-000000000002', 1, true, 100);
    $priceTieUuidEarly->update(['short_label' => 'Quick pick', 'is_recommended' => true]);

    $pricesByUuid = collect([
        [$unavailable, 1],
        [$priceHighUuidEarly, 500],
        [$priceLow, 100],
        [$priceTieUuidEarly, 100],
    ])->map(fn (array $row): ProductDeliveryOptionPriceData => ProductDeliveryOptionPriceData::make(
        currentPrice: $row[1], originalPrice: $row[1], uuid: $row[0]->uuid,
    ));
    $product->load('productDeliveryOptions');
    $priceData = new ProductPriceData(100, 100, false, false, false, null, null, null, null, $pricesByUuid);

    $options = ProductDeliveryOptionsBuilder::build($product, $priceData);

    expect($options->pluck('uuid')->all())->toBe([
        '00000000-0000-7000-8000-000000000002',
        '00000000-0000-7000-8000-000000000003',
        '00000000-0000-7000-8000-000000000004',
        '00000000-0000-7000-8000-000000000001',
    ])->and($options->first()->short_label)->toBe('Quick pick')
        ->and($options->first()->is_recommended)->toBeTrue();
});
