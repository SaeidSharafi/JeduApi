<?php

declare(strict_types=1);

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\System\SettingKeyEnum;
use App\Models\ProductDeliveryOption;
use App\Models\Setting;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\SettingsService;

mutates(ProvisioningPlanResolver::class);

function lmsEightOfflineOption(): ProductDeliveryOption
{
    return ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => FulfillmentTypeEnum::OFFLINE_SERVICE,
        'details_json'     => ['lms_course_id' => 88],
    ]);
}

it('plans lms_eight as a provider and marks it disabled until the integration is configured', function (): void {
    $plan = app(ProvisioningPlanResolver::class)->resolve(lmsEightOfflineOption());

    expect(collect($plan['providers'])->firstWhere('provider', 'lms_eight'))
        ->toMatchArray([
            'provider'            => 'lms_eight',
            'applicable'          => true,
            'readiness'           => 'disabled',
            'configuration_issue' => 'provider_disabled',
        ])
        ->and($plan['status'])->toBe('manual_action_required');
});

it('reports lms_eight ready once the provider is enabled and configured', function (): void {
    Setting::query()->updateOrCreate(
        ['key' => SettingKeyEnum::LMS_EIGHT->value],
        [
            'value' => ['enabled' => true, 'base_url' => 'https://apiwindow.eight.ir/api/shop/v1', 'api_key' => 'test-key', 'origin' => 'https://api.eight.ir', 'timeout' => 15],
            'type'  => 'json',
            'group' => 'integrations',
        ],
    );
    app(SettingsService::class)->forget();

    $plan = app(ProvisioningPlanResolver::class)->resolve(lmsEightOfflineOption());

    expect(collect($plan['providers'])->firstWhere('provider', 'lms_eight'))
        ->toMatchArray(['provider' => 'lms_eight', 'readiness' => 'ready', 'configuration_issue' => null])
        ->and($plan['status'])->toBe('ready');
});
