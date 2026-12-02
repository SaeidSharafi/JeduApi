<?php

declare(strict_types=1);

use App\Contracts\Integrations\LmsEightClientContract;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Provisioning\Providers\LmsEightProvisioningProvider;

mutates(LmsEightProvisioningProvider::class);

it('fails as unrecoverable while the provider is disabled', function (): void {
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->once()->andReturnFalse();

    $enrollment = Enrollment::factory()->create();

    expect(fn (): array => (new LmsEightProvisioningProvider($client))->provision($enrollment))
        ->toThrow(UnrecoverableProvisioningException::class, 'LMS Eight provider is disabled.');
});

it('reports the pending adapter instead of pretending the enrollment succeeded', function (): void {
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->once()->andReturnTrue();
    $client->shouldReceive('assertConfigured')->once();

    $enrollment = Enrollment::factory()->create();

    expect(fn (): array => (new LmsEightProvisioningProvider($client))->provision($enrollment))
        ->toThrow(
            UnrecoverableProvisioningException::class,
            __('messages.provisioning.lms_eight_adapter_pending'),
        );
});
