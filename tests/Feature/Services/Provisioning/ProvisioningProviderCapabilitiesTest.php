<?php

declare(strict_types=1);

use App\Enums\ProvisioningProviderEnum;
use App\Services\Provisioning\ProviderCapabilities;
use App\Services\Provisioning\ProvisioningProviderRegistry;

/*
|--------------------------------------------------------------------------
| Provider capability declarations
|--------------------------------------------------------------------------
|
| #221 AC1: every adapter declares window/revocation/reconciliation/idempotent
| grant and its profile requirements as data, so shared code never infers them
| from the adapter's class. This is a cross-provider declaration test, so it
| deliberately has no `mutates()` target: the one-class-per-file rule exists for
| mutation runs, and mutation cannot attribute a failure to one adapter here.
*/

it('declares the capabilities and profile requirements of every provider', function (
    ProvisioningProviderEnum $provider,
    bool $window,
    bool $revocation,
    bool $reconciliation,
    bool $idempotentGrant,
    array $profileRequirements,
): void {
    $adapter = app(ProvisioningProviderRegistry::class)->resolve($provider);

    expect($adapter->capabilities())->toEqual(new ProviderCapabilities(
        window: $window,
        revocation: $revocation,
        reconciliation: $reconciliation,
        idempotentGrant: $idempotentGrant,
    ))
        ->and($adapter->profileRequirements())->toBe($profileRequirements);
})->with([
    'Moodle' => [
        ProvisioningProviderEnum::MOODLE, true, true, true, true, ['civil_id', 'civil_id_type'],
    ],
    'Moodle Quiz' => [
        ProvisioningProviderEnum::MOODLE_QUIZ, false, true, false, true, ['civil_id', 'civil_id_type'],
    ],
    'Skyroom' => [
        ProvisioningProviderEnum::SKYROOM, false, false, false, true, [],
    ],
    'IMS' => [
        ProvisioningProviderEnum::IMS, false, false, false, false, [],
    ],
    'SpotPlayer' => [
        ProvisioningProviderEnum::SPOTPLAYER, false, false, false, false, [],
    ],
    // The window capability is what the companion spec wires; until then the
    // adapter can provision nothing.
    'LMS Eight' => [
        ProvisioningProviderEnum::LMS_EIGHT, true, false, false, false, ['civil_id', 'civil_id_type'],
    ],
]);
