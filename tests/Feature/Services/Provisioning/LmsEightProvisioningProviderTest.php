<?php

declare(strict_types=1);

use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\Providers\LmsEightProvisioningProvider;

mutates(LmsEightProvisioningProvider::class);

/**
 * The provider adapter is the class under test; the enrollment only needs a
 * product delivery option whose method resolves to no provider, so creating it
 * cannot call `isEnabled()` on the mocked LMS Eight client (EnrollmentObserver
 * resolves the provisioning plan on create).
 */
function lmsEightProviderEnrollment(): Enrollment
{
    $option = ProductDeliveryOption::factory()->create([
        'fulfillment_type' => FulfillmentTypeEnum::IN_PERSON_SERVICE,
        'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
        'details_json'     => ['address' => 'test venue'],
    ]);

    return Enrollment::factory()->create(['product_delivery_option_id' => $option->id]);
}

it('fails as unrecoverable while the provider is disabled', function (): void {
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->once()->andReturnFalse();

    $enrollment = lmsEightProviderEnrollment();

    expect(fn (): array => (new LmsEightProvisioningProvider($client))->provision($enrollment, new AccessWindow(null, null)))
        ->toThrow(UnrecoverableProvisioningException::class, 'LMS Eight provider is disabled.');
});

it('reports the pending adapter instead of pretending the enrollment succeeded', function (): void {
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->once()->andReturnTrue();
    $client->shouldReceive('assertConfigured')->once();

    $enrollment = lmsEightProviderEnrollment();

    expect(fn (): array => (new LmsEightProvisioningProvider($client))->provision($enrollment, new AccessWindow(null, null)))
        ->toThrow(
            UnrecoverableProvisioningException::class,
            __('messages.provisioning.lms_eight_adapter_pending'),
        );
});
