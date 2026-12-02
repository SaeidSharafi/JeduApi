<?php

declare(strict_types=1);

it('get delivery methods correctl for DIGITAL', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::DIGITAL;

    $deliveryMethods = $fulfillmentType->getDeliveryMethods();

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(1)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD);
});

it('get delivery methods correctly for PHYSICAL', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::PHYSICAL;

    $deliveryMethods = $fulfillmentType->getDeliveryMethods();

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(0);
});
it('get delivery methods correctly for ONLINE_SERVICE', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE;

    $deliveryMethods = $fulfillmentType->getDeliveryMethods();

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(4)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_NILIROOM)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_SKYROOM)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::LMS_EIGHT);
});
it('get delivery methods correctly for OFFLINE_SERVICE', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::OFFLINE_SERVICE;

    $deliveryMethods = $fulfillmentType->getDeliveryMethods();

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(2)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::LMS_EIGHT);
});

it('get delivery methods correctly for IN_PERSON_SERVICE', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::IN_PERSON_SERVICE;

    $deliveryMethods = $fulfillmentType->getDeliveryMethods();

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(1)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::IN_PERSON);
});

it('get delivery methods for unknown fulfillment type returns empty array', function (): void {
    $fulfillmentType = 'unknown_fulfillment_type';

    $deliveryMethods = App\Enums\Product\FulfillmentTypeEnum::getDeliveryMethodsFor($fulfillmentType);

    expect($deliveryMethods)->toBeArray()->toHaveCount(0);
});

it('get delivery methods for known fulfillment type returns correct methods', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::DIGITAL->value;

    $deliveryMethods = App\Enums\Product\FulfillmentTypeEnum::getDeliveryMethodsFor($fulfillmentType);

    expect($deliveryMethods)
        ->toBeArray()
        ->toHaveCount(1)
        ->toContain(App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD);
});

it('get delivery methods for invalid fulfillment type returns empty array', function (): void {
    $fulfillmentType = 'invalid_fulfillment_type';

    $deliveryMethods = App\Enums\Product\FulfillmentTypeEnum::getDeliveryMethodsFor($fulfillmentType);

    expect($deliveryMethods)->toBeArray()->toHaveCount(0);
});

it('get delivery methods for empty fulfillment type returns empty array', function (): void {
    $fulfillmentType = '';

    $deliveryMethods = App\Enums\Product\FulfillmentTypeEnum::getDeliveryMethodsFor($fulfillmentType);

    expect($deliveryMethods)->toBeArray()->toHaveCount(0);
});

it('get delivery methods for fulfillment type with no methods returns empty array', function (): void {
    $fulfillmentType = App\Enums\Product\FulfillmentTypeEnum::PHYSICAL->value;

    $deliveryMethods = App\Enums\Product\FulfillmentTypeEnum::getDeliveryMethodsFor($fulfillmentType);

    expect($deliveryMethods)->toBeArray()->toHaveCount(0);
});

/*
|--------------------------------------------------------------------------
| Single mapping
|--------------------------------------------------------------------------
|
| Delivery method to fulfillment type is declared in exactly one place:
| `getDeliveryMethods()`. A reverse table on `DeliveryMethodEnum` used to
| duplicate it and drifted (SpotPlayer reported as online_service), so these
| tests pin the only mapping's integrity.
|
*/

it('lists every delivery method under at least one fulfillment type', function (): void {
    $listed = [];

    foreach (App\Enums\Product\FulfillmentTypeEnum::cases() as $fulfillmentType) {
        $methods = $fulfillmentType->getDeliveryMethods();

        expect(array_unique(array_map(static fn ($method): string => $method->value, $methods)))
            ->toHaveCount(count($methods), "Fulfillment type [{$fulfillmentType->value}] lists a method twice.");

        foreach ($methods as $method) {
            $listed[$method->value][] = $fulfillmentType->value;
        }
    }

    foreach (App\Enums\Product\DeliveryMethodEnum::cases() as $deliveryMethod) {
        expect($listed[$deliveryMethod->value] ?? [])
            ->not->toBeEmpty("Delivery method [{$deliveryMethod->value}] has no fulfillment type.");
    }

    expect($listed[App\Enums\Product\DeliveryMethodEnum::BUNDLE->value])
        ->toBe([App\Enums\Product\FulfillmentTypeEnum::COMPOSITE->value]);
});

it('keeps SpotPlayer offline-only and LMS Eight under both online and offline', function (): void {
    $listed = [];

    foreach (App\Enums\Product\FulfillmentTypeEnum::cases() as $fulfillmentType) {
        foreach ($fulfillmentType->getDeliveryMethods() as $method) {
            $listed[$method->value][] = $fulfillmentType->value;
        }
    }

    // Offline viewing is the product: a download that plays without a connection.
    expect($listed[App\Enums\Product\DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER->value])
        ->toBe([App\Enums\Product\FulfillmentTypeEnum::OFFLINE_SERVICE->value]);

    expect($listed[App\Enums\Product\DeliveryMethodEnum::LMS_EIGHT->value])
        ->toBe([
            App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value,
            App\Enums\Product\FulfillmentTypeEnum::OFFLINE_SERVICE->value,
        ]);
});
