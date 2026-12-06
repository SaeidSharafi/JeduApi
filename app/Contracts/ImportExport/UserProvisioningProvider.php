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
     * which is recorded on the same row a purchase writes. An adapter that
     * can verify the recorded account should do so before creating another.
     */
    public function ensureUser(User $user, ?ProviderIdentityData $recorded = null): ?ProviderIdentityData;

    /**
     * The key today's User data derives for this provider, or null when the
     * provider assigns the id itself and the shop derives no key.
     *
     * An import compares it with the recorded key before calling the provider, so
     * a renamed learner is never silently given a second account.
     */
    public function expectedKey(User $user): ?string;

    /** Whether replay after a crash or an ambiguous response is safe. */
    public function canReplay(): bool;
}
