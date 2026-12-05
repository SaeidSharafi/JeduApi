<?php

declare(strict_types=1);

namespace App\Contracts\Provisioning;

use InvalidArgumentException;

/**
 * The typed record of what a provider granted, stored verbatim beside the
 * attempt outcome.
 *
 * A reference can never lose a field silently: it is stored as its own
 * `toArray()` and rebuilt only through `fromArray()`, which rejects a payload
 * that lost a required identifier.
 */
interface ProvisioningReference
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when a required identifier is absent or invalid.
     */
    public static function fromArray(array $data): static;

    /**
     * @return array<string, mixed> Every constructor field, including explicit nulls.
     */
    public function toArray(): array;
}
