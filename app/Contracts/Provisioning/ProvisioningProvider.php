<?php

declare(strict_types=1);

namespace App\Contracts\Provisioning;

use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProviderCapabilities;

interface ProvisioningProvider
{
    public function provider(): ProvisioningProviderEnum;

    /**
     * The identity table key this adapter's learner belongs to, or null when the
     * provider has no learner account at all (SpotPlayer).
     *
     * It can differ from `provider()`: a quiz grant is another course enrolment
     * on the Moodle learner, so `moodle_quiz` shares the `moodle` identity.
     */
    public function identityProvider(): ?string;

    /**
     * The provider's real abilities, declared as data.
     */
    public function capabilities(): ProviderCapabilities;

    /**
     * The User profile fields that must be present before this provider is
     * called.
     *
     * @return list<string>
     */
    public function profileRequirements(): array;

    /**
     * Resolve the identity to address the learner by, reusing the recorded one.
     *
     * A recorded derived key that disagrees with today's derivation throws
     * before any provider call, so a renamed learner is never granted twice.
     */
    public function resolveIdentity(User $user, ?ProviderIdentity $recorded = null): ?ProviderIdentityData;

    /**
     * The identity a completed provider call actually established.
     */
    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ?ProviderIdentityData;

    /**
     * @param  string|null  $requestId  The attempt correlation id, when the caller has one.
     */
    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
        ?string $requestId = null,
    ): ProvisioningReference;

    /**
     * Move an existing grant onto a new window or lifecycle.
     *
     * Adapters that declare `reconciliation: false` throw instead.
     *
     * @param  array<string, mixed>  $context
     */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window, ?string $requestId = null): ProvisioningReference;

    /**
     * Remove every external provider access granted for the Enrollment.
     *
     * Adapters that declare `revocation: false` throw instead; shared code asks
     * `capabilities()` rather than detecting the adapter by type.
     *
     * @param  string|null  $requestId  The attempt correlation id, when the caller has one.
     * @return array<string, mixed>
     */
    public function revoke(Enrollment $enrollment, ?string $requestId = null): array;
}
