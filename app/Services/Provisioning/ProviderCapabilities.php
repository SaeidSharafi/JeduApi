<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

/**
 * What a provider can actually do, declared by its adapter instead of being
 * inferred from the adapter's class or from an `instanceof` check in shared
 * code.
 *
 * `window` means the provider accepts the resolved access window;
 * `revocation` means a real remote API can remove the granted access;
 * `reconciliation` means an existing grant can be moved onto a new window or
 * lifecycle without re-provisioning; `idempotentGrant` means granting the same
 * learner the same resource twice leaves one usable grant rather than a second
 * duplicate one.
 */
final readonly class ProviderCapabilities
{
    public function __construct(
        public bool $window,
        public bool $revocation,
        public bool $reconciliation,
        public bool $idempotentGrant,
    ) {}
}
