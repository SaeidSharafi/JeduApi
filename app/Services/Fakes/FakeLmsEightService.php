<?php

declare(strict_types=1);

namespace App\Services\Fakes;

use App\Contracts\Integrations\LmsEightClientContract;

/**
 * @codeCoverageIgnore
 */
final class FakeLmsEightService implements LmsEightClientContract
{
    public function isEnabled(): bool
    {
        return true;
    }

    public function assertConfigured(): void {}

    public function isReady(): bool
    {
        return true;
    }
}
