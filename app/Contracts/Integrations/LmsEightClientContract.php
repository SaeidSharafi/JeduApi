<?php

declare(strict_types=1);

namespace App\Contracts\Integrations;

/**
 * Readiness boundary for the LMS Eight integration.
 *
 * The provider has not published its API yet, so this contract deliberately
 * carries only the readiness trio every integration exposes. Enrollment calls
 * are added here once the provider contract is known; inferring request and
 * response shapes before then would bake guesses into the provisioning path.
 */
interface LmsEightClientContract
{
    public function isEnabled(): bool;

    public function assertConfigured(): void;

    public function isReady(): bool;
}
