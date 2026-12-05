<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ReportsGrantedAccess;
use App\Enums\AccessDriftDirectionEnum;
use App\Enums\EnrollmentRevocationStatusEnum;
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
 * allow this learner", while
 * `provider_still_allows_after_expiry` / `provider_ends_earlier` /
 * `unlimited_mismatch` are measured between the local intent and the locally
 * recorded grant. A provider-side window edit is not detectable and must not be
 * claimed.
 *
 * A window that grants more than intended (a later end or an earlier start) is
 * reported as `provider_still_allows_after_expiry`: it is the same
 * security-relevant direction as a provider that keeps access after the window
 * ended. A window that grants less is `provider_ends_earlier`. Reaching
 * `--limit` sets the result's `truncated` flag; rows are never silently lost.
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

        $limit = max(1, $limit);

        // Read one extra row so reaching the cap is reported instead of
        // silently dropping the rest of the candidate set.
        $rows = Enrollment::query()
            ->whereIn('enrollment_status', [
                EnrollmentStatusEnum::ACTIVE->value,
                EnrollmentStatusEnum::SUSPENDED->value,
                EnrollmentStatusEnum::EXPIRED->value,
            ])
            ->with(['productDeliveryOption', 'customer'])
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $truncated   = $rows->count() > $limit;
        $enrollments = $rows->take($limit);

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
            truncated: $truncated,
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
        } elseif (! $this->intendedAllowsAccessNow($enrollment, $intended)) {
            // Intent is "no access now" — the window ended, or the enrollment is
            // suspended. A provider that still lists the learner is the
            // security-relevant drift, whatever the local revocation says.
            if ($snapshot->allowsAccess) {
                $direction = AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY;
            } else {
                $note = 'provider_access_absent_as_expected';
            }
        } elseif (! $snapshot->allowsAccess) {
            if ($this->revocationExplainsAbsence($enrollment, $provider)) {
                // A refund/suspension revocation explains the absence; it is not drift.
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
        } else {
            $direction = $this->windowDirection($granted, $intended);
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

    /**
     * Whether the shop intends the learner to have access right now.
     *
     * A stored expired row whose window was extended in the future derives back
     * to active, so enterability is decided from the window plus the states
     * that are not time-based (suspended/cancelled/awaiting payment).
     */
    private function intendedAllowsAccessNow(Enrollment $enrollment, AccessWindow $intended): bool
    {
        if (in_array($enrollment->enrollment_status, [
            EnrollmentStatusEnum::AWAITING_PAYMENT,
            EnrollmentStatusEnum::SUSPENDED,
            EnrollmentStatusEnum::CANCELLED,
        ], true)) {
            return false;
        }

        return $intended->start !== null
            && ! $intended->start->isFuture()
            && ($intended->end === null || ! $intended->end->isPast());
    }

    /**
     * The direction of a moved window. More access than promised is the
     * security-relevant case and wins when both boundaries move.
     */
    private function windowDirection(
        AccessWindow $granted,
        AccessWindow $intended,
    ): ?AccessDriftDirectionEnum {
        if ($granted->isUnlimited() !== $intended->isUnlimited()) {
            return AccessDriftDirectionEnum::UNLIMITED_MISMATCH;
        }

        if ($this->boundaryLater($granted->end, $intended->end)
            || $this->boundaryEarlier($granted->start, $intended->start)
        ) {
            return AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY;
        }

        if ($this->boundaryEarlier($granted->end, $intended->end)
            || $this->boundaryLater($granted->start, $intended->start)
        ) {
            return AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER;
        }

        return null;
    }

    private function boundaryLater(?CarbonImmutable $granted, ?CarbonImmutable $intended): bool
    {
        return $granted !== null && $intended !== null
                                 && $granted->getTimestamp() - $intended->getTimestamp() > self::DRIFT_THRESHOLD_SECONDS;
    }

    private function boundaryEarlier(?CarbonImmutable $granted, ?CarbonImmutable $intended): bool
    {
        return $granted !== null && $intended !== null
                                 && $intended->getTimestamp() - $granted->getTimestamp() > self::DRIFT_THRESHOLD_SECONDS;
    }

    /**
     * A refund or suspension revocation explains why the provider no longer
     * lists the learner, so an absence in that state is not drift.
     */
    private function revocationExplainsAbsence(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
    ): bool {
        $providerStatus = data_get(
            $enrollment->provisioning_data,
            "revocation.providers.{$provider->value}.status",
        );

        if (in_array($providerStatus, [
            EnrollmentRevocationStatusEnum::REVOKED->value,
            EnrollmentRevocationStatusEnum::PENDING->value,
        ], true)) {
            return true;
        }

        return in_array($enrollment->revocation_status, [
            EnrollmentRevocationStatusEnum::REVOKED,
            EnrollmentRevocationStatusEnum::PENDING,
        ], true);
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
            repairable: $repairable,
            repaired: $repaired,
            note: $note,
        );
    }
}
