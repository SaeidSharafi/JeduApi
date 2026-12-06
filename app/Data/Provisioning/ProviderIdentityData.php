<?php

declare(strict_types=1);

namespace App\Data\Provisioning;

use App\Enums\ProviderKeySourceEnum;

/**
 * The identity the shop is about to address a learner by at one provider.
 *
 * `key` is the username the shop derives or the provider assigns; `externalId`
 * is the provider's own learner id, cached so a repeat purchase never asks the
 * provider to find-or-create the same person again.
 */
final readonly class ProviderIdentityData
{
    public function __construct(
        public ?string $key,
        public ?string $externalId,
        public ProviderKeySourceEnum $source,
    ) {}
}
