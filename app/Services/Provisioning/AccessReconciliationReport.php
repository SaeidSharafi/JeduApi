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
use App\Services\Enrollment\EnrollmentAccessState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        private EnrollmentAccessState $accessState,
    ) {}

    public function run(
        ?ProvisioningProviderEnum $provider = null,
        bool $repair = false,
        int $limit = 500,
    ): AccessReconciliationResult {
        $adapters = $this->windowAdapters($provider);
        $limit    = max(1, $limit);

        // Account for the selected provider before applying the report cap.
        // Missing/malformed references on these successful outcomes are unknown,
        // not silently skipped as if they were healthy.
        $rows = Enrollment::query()
            ->whereIn('enrollment_status', [
                EnrollmentStatusEnum::ACTIVE->value,
                EnrollmentStatusEnum::SUSPENDED->value,
                EnrollmentStatusEnum::EXPIRED->value,
            ])
            ->where(function (Builder $query) use ($adapters): void {
                foreach (array_keys($adapters) as $key) {
                    $query->orWhere("provisioning_data->providers->{$key}->status", ProvisioningOutcomeStatusEnum::SUCCESS->value);
                }
            })
            ->with(['productDeliveryOption', 'customer'])
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $truncated   = $rows->count() > $limit;
        $enrollments = $rows->take($limit);

        $entries = [];

        foreach ($enrollments as $enrollment) {
            foreach ($adapters as $key => $adapter) {
                $outcome = data_get($enrollment->provisioning_data, "providers.{$key}");
                if (is_array($outcome) && ($outcome['status'] ?? null) === ProvisioningOutcomeStatusEnum::SUCCESS->value) {
                    $entries[] = $this->compare($enrollment, ProvisioningProviderEnum::from($key), $adapter, $outcome, $repair);
                }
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

        if (! is_array($outcome['data'] ?? null) || $outcome['data'] === []) {
            return $this->entry(
                $enrollment,
                $provider,
                intended: $intended,
                granted: null,
                snapshot: ProviderGrantSnapshot::unreachable(),
                unknown: true,
                note: 'grant_reference_missing',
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

        $decision           = $this->accessState->decision($enrollment);
        $revocationRecorded = $enrollment->revocation_status                                              !== null
            || data_get($enrollment->provisioning_data, "revocation.providers.{$provider->value}.status") !== null;
        $intendsAccess   = $decision->enterable && ! $revocationRecorded;
        $windowDirection = $granted === null ? null : $this->windowDirection($granted, $intended);

        if (! $snapshot->reachable || $snapshot->allowsAccess === null) {
            $unknown = true;
            $note    = $snapshot->reachable ? 'provider_access_unknown' : 'provider_unreachable';
        } elseif (! $intendsAccess) {
            if ($snapshot->allowsAccess) {
                $direction = AccessDriftDirectionEnum::PROVIDER_STILL_ALLOWS_AFTER_EXPIRY;
                $note      = match (true) {
                    $revocationRecorded                                   => 'provider_access_present_despite_revocation',
                    $decision->status === EnrollmentStatusEnum::SUSPENDED => 'provider_access_present_while_suspended',
                    $intended->start  === null                            => 'provider_access_present_without_start',
                    $intended->start->isFuture()                          => 'provider_access_present_before_start',
                    default                                               => null,
                };
            } else {
                $note = 'provider_access_absent_as_expected';
            }
        } elseif (! $snapshot->allowsAccess) {
            // A missing membership is a discrepancy, but it does not by itself
            // prove a window mismatch or authorize creating a grant.
            $direction = AccessDriftDirectionEnum::PROVIDER_ENDS_EARLIER;
            $note      = 'provider_membership_missing';
        } elseif ($grantedInvalid) {
            $unknown = true;
            $note    = 'granted_window_invalid';
        } elseif ($granted === null) {
            $unknown = true;
            $note    = 'granted_window_missing';
        } else {
            $direction = $windowDirection;
        }

        $repairable = $intendsAccess && $snapshot->allowsAccess === true
                                     && $this->isRepairable($adapter, $windowDirection);
        $repaired = false;

        if ($repair && $repairable) {
            try {
                $repaired = $this->attempts->recordAccessReconciliation($enrollment, [
                    'reason'          => 'Access reconciliation report queued window-drift repair',
                    'status'          => EnrollmentStatusEnum::ACTIVE->value,
                    'expected_window' => [
                        'start' => $intended->start?->toISOString(),
                        'end'   => $intended->end?->toISOString(),
                    ],
                    'inspected_grant' => $outcome,
                ], repairProvider: $provider);
                if (! $repaired) {
                    $note = 'repair_skipped_stale_or_busy';
                }
            } catch (Throwable $exception) {
                report($exception);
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

    private function isRepairable(ProvisioningProvider $adapter, ?AccessDriftDirectionEnum $direction): bool
    {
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

    /** @return array<string, ProvisioningProvider> */
    private function windowAdapters(?ProvisioningProviderEnum $only): array
    {
        $adapters = [];

        foreach ($only === null ? ProvisioningProviderEnum::cases() : [$only] as $provider) {
            try {
                $adapter = $this->providers->resolve($provider);
            } catch (InvalidArgumentException $exception) {
                if ($only !== null) {
                    throw new InvalidArgumentException("Provider [{$provider->value}] has no provisioning adapter.", previous: $exception);
                }

                continue;
            }

            if ($adapter->capabilities()->window) {
                $adapters[$provider->value] = $adapter;
            } elseif ($only !== null) {
                throw new InvalidArgumentException("Provider [{$provider->value}] does not declare window support.");
            }
        }

        ksort($adapters);

        return $adapters;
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
