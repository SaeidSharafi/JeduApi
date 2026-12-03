<?php

declare(strict_types=1);

use App\Data\Shop\Product\ProductDeliveryOptionsBuilder;
use App\Data\Shop\ProductDeliveryOptionPriceData;
use App\Data\Shop\ProductPriceData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use Illuminate\Support\Carbon;

it('orders buyable options first then sort order, displayed price, and uuid', function (): void {
    Carbon::setTestNow('2026-12-03 12:00:00');
    $product = Product::factory()->create();

    $makeOption = function (string $uuid, int $order, array $attributes = []) use ($product): ProductDeliveryOption {
        $option = ProductDeliveryOption::factory()->create(array_merge([
            'product_id' => $product->id,
            'status'     => PublicationStatusEnum::PUBLISHED,
            'sort_order' => $order,
        ], $attributes));
        $option->forceFill(['uuid' => $uuid])->saveQuietly();

        return $option;
    };

    $full = $makeOption('00000000-0000-7000-8000-000000000005', 0, [
        'capacity' => 1, 'enrolled_count' => 1, 'reserved_count' => 0,
    ]);
    $closed = $makeOption('00000000-0000-7000-8000-000000000006', 0, [
        'registration_end_date' => now()->subDay(),
    ]);
    $priceHighUuidEarly = $makeOption('00000000-0000-7000-8000-000000000004', 1);
    $priceLow           = $makeOption('00000000-0000-7000-8000-000000000003', 1);
    $priceTieUuidEarly  = $makeOption('00000000-0000-7000-8000-000000000002', 1);
    $priceTieUuidEarly->update(['short_label' => 'Quick pick', 'is_recommended' => true]);

    $pricesByUuid = collect([
        [$full, 1], [$closed, 2], [$priceHighUuidEarly, 500], [$priceLow, 100], [$priceTieUuidEarly, 100],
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
        '00000000-0000-7000-8000-000000000005',
        '00000000-0000-7000-8000-000000000006',
    ])->and($options->first()->short_label)->toBe('Quick pick')
        ->and($options->first()->is_recommended)->toBeTrue();
});

it('reports remaining capacity and the derived unavailable reason', function (): void {
    Carbon::setTestNow('2026-12-03 12:00:00');
    $product = Product::factory()->create();
    $options = collect([
        ['full', ['capacity' => 3, 'enrolled_count' => 2, 'reserved_count' => 1]],
        ['ended', ['capacity' => 5, 'registration_end_date' => now()->subDay()]],
        ['not_started', ['capacity' => 5, 'registration_start_date' => now()->addDay()]],
        ['buyable', ['capacity' => 5, 'enrolled_count' => 1, 'reserved_count' => 1]],
        ['unlimited', ['capacity' => null]],
    ])->mapWithKeys(function (array $case) use ($product): array {
        [$key, $attributes] = $case;
        $option             = ProductDeliveryOption::factory()->create(array_merge([
            'product_id'       => $product->id,
            'sort_order'       => 0,
            'is_recommended'   => false,
            'status'           => PublicationStatusEnum::PUBLISHED,
            'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => DeliveryMethodEnum::LIVE_SESSION_SKYROOM,
        ], $attributes));
        $option->setRelation('product', $product);

        return [$key => $option];
    });
    $product->setRelation('productDeliveryOptions', $options->values());
    $prices = $options->map(fn (ProductDeliveryOption $option): ProductDeliveryOptionPriceData => ProductDeliveryOptionPriceData::make(
        currentPrice: 100, originalPrice: 100, uuid: $option->uuid,
    ));
    $priceData = new ProductPriceData(100, 100, false, false, false, null, null, null, null, $prices);

    $payload = ProductDeliveryOptionsBuilder::build($product, $priceData)->keyBy('uuid');

    expect($payload->get($options['full']->uuid)->remaining_capacity)->toBe(0)
        ->and($payload->get($options['full']->uuid)->is_purchasable)->toBeFalse()
        ->and($payload->get($options['buyable']->uuid)->is_purchasable)->toBeTrue()
        ->and($payload->get($options['full']->uuid)->toArray()['unavailable_reason'])->toBe('full')
        ->and($options->mapWithKeys(fn (ProductDeliveryOption $option, string $key) => [
            $key => $payload->get($option->uuid)->unavailable_reason?->value,
        ])->all())
        ->toBe(['full' => 'full', 'ended' => 'ended', 'not_started' => 'not_started', 'buyable' => null, 'unlimited' => null])
        ->and($payload->get($options['unlimited']->uuid)->remaining_capacity)->toBeNull();
});

it('composes option details and falls back to the in-person address', function (): void {
    $product = Product::factory()->create(['event_start_at' => '2026-12-25 09:00:00']);
    $option  = ProductDeliveryOption::factory()->create([
        'product_id'       => $product->id,
        'sort_order'       => 0,
        'is_recommended'   => false,
        'fulfillment_type' => FulfillmentTypeEnum::IN_PERSON_SERVICE,
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'capacity'         => 18,
        'access_days'      => 42,
        'details_json'     => ['start_date' => '2026-12-20', 'address' => 'Main hall, 3rd floor', 'includes' => ['Workbook', 'Recording']],
    ]);
    $option->setRelation('product', $product);
    $product->setRelation('productDeliveryOptions', collect([$option]));
    $price     = ProductDeliveryOptionPriceData::make(currentPrice: 100, originalPrice: 100, uuid: $option->uuid);
    $priceData = new ProductPriceData(100, 100, false, false, false, null, null, null, null, collect([$price]));

    $payload = ProductDeliveryOptionsBuilder::build($product, $priceData, useModelFactory: true)->first();

    expect($payload->details->toArray())->toBe([
        'starts_at'            => Hekmatinasser\Verta\Verta::instance('2026-12-20')->format('Y-m-d'),
        'venue'                => 'Main hall, 3rd floor',
        'capacity'             => 18,
        'access_duration_days' => 42,
        'includes'             => ['Workbook', 'Recording'],
    ]);

    $option->update(['details_json' => array_merge($option->details_json, ['venue' => 'Studio A'])]);
    $explicitVenuePayload = ProductDeliveryOptionsBuilder::build($product, $priceData, useModelFactory: true)->first();

    expect($explicitVenuePayload->details->venue)->toBe('Studio A')
        ->and($explicitVenuePayload->details->toArray()['starts_at'])
        ->toBe(Hekmatinasser\Verta\Verta::instance('2026-12-20')->format('Y-m-d'));

    $option->update(['details_json' => ['address' => 'Main hall, 3rd floor']]);
    $eventDateFallback = ProductDeliveryOptionsBuilder::build($product, $priceData, useModelFactory: true)->first();

    expect($eventDateFallback->details->toArray()['starts_at'])
        ->toBe(Hekmatinasser\Verta\Verta::instance('2026-12-25')->format('Y-m-d'));
});
