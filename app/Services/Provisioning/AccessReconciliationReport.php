<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ReportsGrantedAccess;
use App\Enums\AccessDriftDirectionEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Enrollment\AccessWindowResolver;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Compares the access window the shop intends with the access a provider holds.
 *
 * Intended came from `AccessWindowResolver::for()`; granted is the window
 * persisted at the last successful grant (`provisioning_data.providers.<p>.window`).
 * Neither provider can report its own window bounds today (B1): Moodle exposes
 * membership without enrolment dates, and LMS Eight's active-course list has no
 * window fields. Live membership therefore answers only "does the provider still
 * allow this learner", while `provider_ends_earlier` and `unlimited_mismatch`
 * measure drift between the local intent and the locally recorded grant. A
 * provider-side window edit is not detectable and must not be claimed.
 *
 * Report-only runs read the database and the provider; they never create an
 * attempt, write `reconciliation.status`, revoke access, or create an account.
 * `--repair` queues the existing access-reconciliation attempt (requested
 * status `active`) only for idempotent window drift and leaves every other
 * direction untouched.
 */
final readonly class AccessReconciliationReport
{
    /** Strictly more than one day between boundaries is drift. */
    private const int DRIFT_THRESHOLD_SECONDS = 86400;

    public function __construct(
        private AccessWindowResolver $windows,
        private ProvisioningProviderRegistry $providers,
        private ProvisioningAttemptService $attempts,
    ) {}

    public function run(
        ?ProvisioningProviderEnum $provider = null,
        bool $repair = false,
        int $limit = 500,
    ): AccessReconciliationResult {
        $this->assertProviderSupportsWindows($provider);

        $enrollments = Enrollment::query()
            ->whereIn('enrollment_status', [
                EnrollmentStatusEnum::ACTIVE->value,
                EnrollmentStatusEnum::SUSPENDED->value,
                EnrollmentStatusEnum::EXPIRED->value,
            ])
            ->with(['productDeliveryOption', 'customer'])
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $entries = [];

        foreach ($enrollments as $enrollment) {
            foreach ($this->candidates($enrollment, $provider) as [$providerEnum, $adapter, $outcome]) {
                $entries[] = $this->compare($enrollment, $providerEnum, $adapter, $outcome, $repair);
            }
        }

        return new AccessReconciliationResult(
            entries: $entries,
            enrollmentsScanned: $enrollments->count(),
            provider: $provider?->value,
            repair: $repair,
        );
    }

    /**
     * @return list<array{0: ProvisioningProviderEnum, 1: ProvisioningProvider, 2: array<string, mixed>}>
     */
    private function candidates(Enrollment $enrollment, ?ProvisioningProviderEnum $only): array
    {
        $outcomes = data_get($enrollment->provisioning_data, 'providers', []);
        if (! is_array($outcomes)) {
            return [];
        }

        $candidates = [];

        foreach ($outcomes as $key => $outcome) {
            if (! is_string($key) || ! is_array($outcome)) {
                continue;
            }

            $providerEnum = ProvisioningProviderEnum::tryFrom($key);
            if ($providerEnum === null || ($only !== null && $providerEnum !== $only)) {
                continue;
            }

            try {
                $adapter = $this->providers->resolve($providerEnum);
            } catch (InvalidArgumentException) {
                continue;
            }

            if (! $adapter->capabilities()->window) {
                continue;
            }

            if (($outcome['status'] ?? null) !== ProvisioningOutcomeStatusEnum::SUCCESS->value) {
                continue;
            }

            $reference = $outcome['data'] ?? null;
            if (! is_array($reference) || $reference === []) {
                continue;
            }

            $candidates[] = [$providerEnum, $adapter, $outcome];
        }

        usort(
            $candidates,
            static fn (array $left, array $right): int => $left[0]->value <=> $right[0]->value,
        );

        return $candidates;
    }

    /** @param array<string, mixed> $outcome */
    private function compare(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
        ProvisioningProvider $adapter,
        array $outcome,
        bool $repair,
    ): AccessReconciliationEntry {
        try {
            $intended = $this->windows->for($enrollment);
        } catch (UnrecoverableProvisioningException) {
            return $this->entry(
                $enrollment,
                $provider,
                intended: null,
                granted: null,
                snapshot: ProviderGrantSnapshot::unreachable(),
                unknown: true,
                note: 'invalid_intended_window',
            );
        }

        $snapshot = $adapter instanceof ReportsGrantedAccess
            ? $adapter->inspectGrant($enrollment)
            : ProviderGrantSnapshot::unreachable();

        $grantedInvalid = false;
        try {
            $granted = $this->grantedWindow($outcome);
        } catch (Throwable) {
            $granted        = null;
            $grantedInvalid = true;
        }

        $direction = null;
        $unknown   = false;
        $note      = null;

        if (! $snapshot->reachable || $snapshot->allowsAccess === null) {
            $unknown = true;
            $note    = $snapshot->reachable ? 'provider_access_unknown' : 'provider_unreachable';
        } elseif ($intended->end !== null && $intended->end->isPast()) {
            // The provider still lists the learner after the intended expiry;
            // the local revocation block is irrelevant here because access
            // should already be gone.
            if ($snapshot->allowsAccess) {
                $direction = AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY;
            } else {
                $note = 'provider_access_absent_as_expected';
            }
        } elseif (! $snapshot->allowsAccess) {
            if ($this->revocationRecorded($enrollment, $provider)) {
                // A refund/revocation explains the absence; it is not drift.
                $note = 'revocation_recorded';
            } else {
                $direction = AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER;
            }
        } elseif ($grantedInvalid) {
            $unknown = true;
            $note    = 'granted_window_invalid';
        } elseif ($granted === null) {
            $unknown = true;
            $note    = 'granted_window_missing';
        } elseif ($granted->isUnlimited() !== $intended->isUnlimited()) {
            $direction = AccessDriftDirectionEnum::UNLIMITED_MISMATCH;
        } elseif ($this->endsMoreThanOneDayEarlier($granted, $intended)) {
            $direction = AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER;
        }

        $repairable = $this->isRepairable($enrollment, $adapter, $direction);
        $repaired   = false;

        if ($repair && $repairable) {
            try {
                $this->attempts->recordAccessReconciliation($enrollment, [
                    'reason' => 'Access reconciliation report repaired window drift',
                    'status' => EnrollmentStatusEnum::ACTIVE->value,
                ]);
                $repaired = true;
            } catch (Throwable) {
                $note = 'repair_failed';
            }
        }

        return $this->entry(
            $enrollment,
            $provider,
            $intended,
            $granted,
            $snapshot,
            $direction,
            $unknown,
            $repairable,
            $repaired,
            $note,
        );
    }

    private function endsMoreThanOneDayEarlier(AccessWindow $granted, AccessWindow $intended): bool
    {
        if ($granted->end === null || $intended->end === null) {
            return false;
        }

        if (! $granted->end->lessThan($intended->end)) {
            return false;
        }

        return $intended->end->getTimestamp() - $granted->end->getTimestamp() > self::DRIFT_THRESHOLD_SECONDS;
    }

    /**
     * A locally recorded revocation explains why the provider no longer lists
     * the learner, so an absence in that state is not drift.
     */
    private function revocationRecorded(Enrollment $enrollment, ProvisioningProviderEnum $provider): bool
    {
        if ($enrollment->revocation_status !== null) {
            return true;
        }

        return is_array(data_get($enrollment->provisioning_data, "revocation.providers.{$provider->value}"));
    }

    private function isRepairable(
        Enrollment $enrollment,
        ProvisioningProvider $adapter,
        ?AccessDriftDirectionEnum $direction,
    ): bool {
        if ($direction === null || $enrollment->enrollment_status === EnrollmentStatusEnum::SUSPENDED) {
            return false;
        }

        if (! in_array($direction, [
            AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER,
            AccessDriftDirectionEnum::UNLIMITED_MISMATCH,
        ], true)) {
            return false;
        }

        $capabilities = $adapter->capabilities();

        return $capabilities->window
            && $capabilities->idempotentGrant
            && $capabilities->reconciliation;
    }

    private function assertProviderSupportsWindows(?ProvisioningProviderEnum $provider): void
    {
        if ($provider === null) {
            return;
        }

        try {
            $adapter = $this->providers->resolve($provider);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException("Provider [{$provider->value}] has no provisioning adapter.");
        }

        if (! $adapter->capabilities()->window) {
            throw new InvalidArgumentException("Provider [{$provider->value}] does not declare window support.");
        }
    }

    /** @param array<string, mixed> $outcome */
    private function grantedWindow(array $outcome): ?AccessWindow
    {
        $window = $outcome['window'] ?? null;
        if (! is_array($window) || (! array_key_exists('start', $window) && ! array_key_exists('end', $window))) {
            return null;
        }

        return new AccessWindow(
            start: $this->boundary($window['start'] ?? null),
            end: $this->boundary($window['end'] ?? null),
        );
    }

    private function boundary(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Stored access window boundary is invalid.');
        }

        return CarbonImmutable::parse($value);
    }

    private function entry(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
        ?AccessWindow $intended,
        ?AccessWindow $granted,
        ProviderGrantSnapshot $snapshot,
        ?AccessDriftDirectionEnum $direction = null,
        bool $unknown = false,
        bool $repairable = false,
        bool $repaired = false,
        ?string $note = null,
    ): AccessReconciliationEntry {
        return new AccessReconciliationEntry(
            provider: $provider->value,
            enrollmentUuid: $enrollment->uuid,
            enrollmentStatus: $enrollment->enrollment_status->value,
            intended: $intended,
            granted: $granted,
            allowsAccess: $snapshot->allowsAccess,
            direction: $direction,
            unknown: $unknown,
            reachable: $snapshot->reachable,
            windowKnown: $snapshot->windowKnown,
            repairable: $repairable,
            repaired: $repaired,
            note: $note,
        );
    }
}
