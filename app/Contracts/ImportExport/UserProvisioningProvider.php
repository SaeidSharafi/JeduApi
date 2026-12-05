<?php

declare(strict_types=1);

namespace App\Contracts\ImportExport;

use App\Data\Provisioning\ProviderIdentityData;
use App\Models\User;

/** Standalone account capability; it never enrolls a user or issues access grants. */
interface UserProvisioningProvider
{
    /**
     * Ensure the standalone account exists and return the identity it established,
     * which is recorded on the same row a purchase writes.
     */
    public function ensureUser(User $user): ?ProviderIdentityData;

    /** Whether replay after a crash or an ambiguous response is safe. */
    public function canReplay(): bool;
}
