<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\ProductableEnum;
use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningReadinessEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Exceptions\BundleStructuralInvariantException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\ProvisioningErrorContext;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\ProvisioningAttempt;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProvisioningAttemptService
{
    public function __construct(
        private readonly ProvisioningProviderRegistry $providers,
        private readonly EnrollmentManagementPolicy $management,
    ) {}

    public function queue(
        Enrollment $enrollment,
        ProvisioningTriggerEnum $trigger,
        ?int $staffId = null,
        ProvisioningProviderEnum $provider = ProvisioningProviderEnum::MOODLE
    ): ProvisioningAttempt {
        return DB::transaction(function () use ($enrollment, $trigger, $staffId, $provider): ProvisioningAttempt {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            if (! $this->management->supportsManagedProvisioning($enrollment)) {
                throw new UnrecoverableProvisioningException(
                    __('messages.enrollments.provisioning_incomplete')
                );
            }
            $enrollment->loadMissing('productDeliveryOption.product');
            if ($enrollment->productDeliveryOption?->product?->productable_type === ProductableEnum::BUNDLE->value) {
                throw new BundleStructuralInvariantException();
            }
            $active = ProvisioningAttempt::query()
                ->where('enrollment_id', $enrollment->id)
                ->where('provider', $provider->value)
                ->whereIn('status', [
                    ProvisioningAttemptStatusEnum::QUEUED,
                    ProvisioningAttemptStatusEnum::RUNNING,
                    ProvisioningAttemptStatusEnum::RETRY_SCHEDULED,
                ])
                ->latest('id')
                ->first();
            if ($active) {
                return $active;
            }
            $sequence = ((int) ProvisioningAttempt::query()
                ->where('enrollment_id', $enrollment->id)
                ->where('provider', $provider->value)
                ->max('sequence')) + 1;

            return ProvisioningAttempt::query()->create([
                'enrollment_id' => $enrollment->id,
                'provider'      => $provider,
                'trigger'       => $trigger,
                'status'        => ProvisioningAttemptStatusEnum::QUEUED,
                'sequence'      => $sequence,
                'retryable'     => true,
                'staff_id'      => $staffId,
                'queued_at'     => now(),
            ]);
        });
    }

    public function start(int $attemptId): ?ProvisioningAttempt
    {
        return DB::transaction(function () use ($attemptId): ?ProvisioningAttempt {
            $attempt = ProvisioningAttempt::query()->lockForUpdate()->find($attemptId);
            if (! $attempt
                || ! in_array($attempt->status, [
                    ProvisioningAttemptStatusEnum::QUEUED,
                    ProvisioningAttemptStatusEnum::RETRY_SCHEDULED,
                ], true)
            ) {
                return null;
            }

            $attempt->forceFill([
                'status'     => ProvisioningAttemptStatusEnum::RUNNING,
                'running_at' => now(),
            ])->save();

            return $attempt->fresh(['enrollment.customer', 'enrollment.productDeliveryOption']);
        });
    }

    public function succeed(
        ProvisioningAttempt $attempt,
        ProvisioningReference $reference,
        ?AccessWindow $window = null
    ): void {
        DB::transaction(function () use ($attempt, $reference, $window): void {
            $lockedAttempt = ProvisioningAttempt::query()->lockForUpdate()->find($attempt->id);
            if (! $lockedAttempt || $lockedAttempt->status !== ProvisioningAttemptStatusEnum::RUNNING) {
                return;
            }

            $lockedAttempt->forceFill([
                'status'       => ProvisioningAttemptStatusEnum::SUCCEEDED,
                'retryable'    => false,
                'succeeded_at' => now(),
            ])->save();

            $enrollment = Enrollment::query()->lockForUpdate()->find($lockedAttempt->enrollment_id);
            if (! $enrollment) {
                return;
            }

            $data             = $enrollment->provisioning_data ?? [];
            $provider         = $lockedAttempt->provider->value;
            $existingSequence = (int) data_get($data, "providers.{$provider}.attempt_sequence", 0);
            if ($lockedAttempt->sequence < $existingSequence) {
                return;
            }

            $isAccessReconciliation = $this->isAccessReconciliation($lockedAttempt);
            $previousOutcome        = $isAccessReconciliation ? data_get($data, "providers.{$provider}") : null;
            $outcome                = array_replace(is_array($previousOutcome) ? $previousOutcome : [], [
                'status'           => ProvisioningOutcomeStatusEnum::SUCCESS->value,
                'attempt_sequence' => $lockedAttempt->sequence,
                'data'             => $reference->toArray(),
            ]);
            unset($outcome['last_error']);
            // Only replace the confirmed window when this attempt actually granted one.
            if ($window !== null) {
                $outcome['window'] = [
                    'start' => $window->start?->toISOString(),
                    'end'   => $window->end?->toISOString(),
                ];
            }
            data_set($data, "providers.{$provider}", $outcome);
            if ($isAccessReconciliation) {
                data_set($data, 'reconciliation.status', $this->reconciliationStatus($lockedAttempt->enrollment_id));
            }
            $enrollment->provisioning_data = $data;
            if (! $isAccessReconciliation) {
                $this->resolveEnrollment($enrollment);
            }
            $enrollment->save();

            $this->settleRevocationAfterProvisioning($enrollment);
        });
    }

    public function scheduleRetry(ProvisioningAttempt $attempt): void
    {
        DB::transaction(function () use ($attempt): void {
            $locked = ProvisioningAttempt::query()->lockForUpdate()->find($attempt->id);
            if (! $locked || $locked->status !== ProvisioningAttemptStatusEnum::RUNNING) {
                return;
            }
            $locked->forceFill([
                'status'             => ProvisioningAttemptStatusEnum::RETRY_SCHEDULED,
                'retry_scheduled_at' => now(),
            ])->save();
        });
    }

    public function manuallyResolve(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
        ProvisioningReference $reference,
        string $reason,
        int $staffId
    ): ProvisioningAttempt {
        return DB::transaction(function () use (
            $enrollment,
            $provider,
            $reference,
            $reason,
            $staffId
        ): ProvisioningAttempt {
            $attempt = ProvisioningAttempt::query()->create([
                'enrollment_id' => $enrollment->id,
                'provider'      => $provider,
                'trigger'       => ProvisioningTriggerEnum::MANUAL,
                'status'        => ProvisioningAttemptStatusEnum::SUCCEEDED,
                'sequence'      => ((int) ProvisioningAttempt::query()->where('enrollment_id', $enrollment->id)
                    ->where('provider', $provider->value)->max('sequence')) + 1,
                'retryable'        => false,
                'staff_id'         => $staffId,
                'succeeded_at'     => now(),
                'failure_metadata' => ['reason' => mb_substr($reason, 0, 500)],
            ]);
            $this->mergeManualProviderOutcome($enrollment, $provider, ProvisioningOutcomeStatusEnum::SUCCESS->value,
                $reference);

            return $attempt;
        });
    }

    public function waive(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
        string $reason,
        int $staffId
    ): ProvisioningAttempt {
        return DB::transaction(function () use ($enrollment, $provider, $reason, $staffId): ProvisioningAttempt {
            $attempt = ProvisioningAttempt::query()->create([
                'enrollment_id' => $enrollment->id,
                'provider'      => $provider,
                'trigger'       => ProvisioningTriggerEnum::MANUAL,
                'status'        => ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED,
                'sequence'      => ((int) ProvisioningAttempt::query()
                    ->where('enrollment_id', $enrollment->id)->where('provider', $provider->value)->max('sequence'))
                    + 1,
                'retryable'                 => false,
                'staff_id'                  => $staffId,
                'failure_message'           => mb_substr($reason, 0, 1000),
                'failure_metadata'          => ['waived' => true],
                'failed_at'                 => now(),
                'manual_action_required_at' => now(),
            ]);
            $this->mergeManualProviderOutcome($enrollment, $provider, ProvisioningOutcomeStatusEnum::WAIVED->value, null);

            return $attempt;
        });
    }

    public function recalculate(Enrollment $enrollment): void
    {
        $this->resolveEnrollment($enrollment);
    }

    /**
     * @param  array{
     *     reason: string, status?: string, access_start_date?: string|null, access_end_date?: string|null,
     *     expected_window?: array{start: string|null, end: string|null}, inspected_grant?: array<string, mixed>
     * }  $context
     */
    public function recordAccessReconciliation(
        Enrollment $enrollment,
        array $context,
        ?int $staffId = null,
        ?ProvisioningProviderEnum $repairProvider = null,
    ): bool {
        return DB::transaction(function () use ($enrollment, $context, $staffId, $repairProvider): bool {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            if (! $this->management->supportsManagedProvisioning($enrollment)) {
                return false;
            }

            $providers            = collect($enrollment->provisioning_plan['providers'] ?? [])->pluck('provider')->unique();
            $data                 = $enrollment->provisioning_data ?? [];
            $manualActionRequired = false;
            $queued               = [];

            if ($repairProvider !== null && (! $providers->containsStrict($repairProvider->value)
                || ! $this->canQueueWindowRepair($enrollment, $repairProvider, $context))) {
                return false;
            }

            foreach ($providers as $provider) {
                $providerEnum = ProvisioningProviderEnum::tryFrom((string) $provider);
                if ($providerEnum === null || ($repairProvider !== null && $providerEnum !== $repairProvider)) {
                    continue;
                }

                $adapter    = $this->providers->resolve($providerEnum);
                $references = data_get($data, "providers.{$providerEnum->value}.data", []);
                $supported  = $this->canReconcileAccess($adapter, $context, $references);

                // A first grant can be running before there is any stored reference.
                // Reject date edits in that case too: its window may already be in flight.
                $isDateEdit = array_key_exists('access_start_date', $context) || array_key_exists('access_end_date', $context);
                if (($supported || $isDateEdit) && $this->hasActiveReconciliationConflict($enrollment, $providerEnum)) {
                    if ($repairProvider !== null) {
                        return false;
                    }

                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'enrollment' => __('messages.action_in_progress'),
                    ]);
                }

                $metadata = [
                    'kind'              => 'access_reconciliation',
                    'requested_status'  => $context['status']            ?? null,
                    'access_start_date' => $context['access_start_date'] ?? null,
                    'access_end_date'   => $context['access_end_date']   ?? null,
                ];
                if ($repairProvider !== null) {
                    $metadata['repair_only']             = true;
                    $metadata['expected_window']         = $context['expected_window'];
                    $metadata['expected_grant_sequence'] = (int) ($context['inspected_grant']['attempt_sequence'] ?? 0);
                }

                $attempt = ProvisioningAttempt::query()->create([
                    'enrollment_id'             => $enrollment->id,
                    'provider'                  => $providerEnum,
                    'trigger'                   => ProvisioningTriggerEnum::MANUAL,
                    'status'                    => $supported ? ProvisioningAttemptStatusEnum::QUEUED : ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED,
                    'sequence'                  => $this->nextSequence($enrollment, $providerEnum),
                    'retryable'                 => false,
                    'staff_id'                  => $staffId,
                    'failure_message'           => $supported ? null : mb_substr($context['reason'], 0, 1000),
                    'failure_metadata'          => $metadata,
                    'manual_action_required_at' => $supported ? null : now(),
                ]);
                $manualActionRequired = $manualActionRequired || ! $supported;
                if ($supported) {
                    $queued[] = $attempt->id;
                }
            }

            data_set($data, 'reconciliation.status', $this->initialReconciliationStatus($enrollment, $manualActionRequired));
            $enrollment->forceFill(['provisioning_data' => $data])->save();

            foreach ($queued as $attemptId) {
                DB::afterCommit(static function () use ($attemptId): void {
                    ProvisionEnrollmentProviderJob::dispatch($attemptId);
                });
            }

            return $queued !== [];
        });
    }

    /** @param  array<string, mixed>  $metadata */
    public function fail(
        ProvisioningAttempt $attempt,
        Throwable $exception,
        bool $manualAction = false,
        array $metadata = [],
        bool $terminalQueueFailure = false,
    ): void {
        $enrollmentToSettle = DB::transaction(function () use ($attempt, $exception, $manualAction, $metadata, $terminalQueueFailure): ?Enrollment {
            $locked = ProvisioningAttempt::query()->lockForUpdate()->find($attempt->id);
            if (! $locked || $locked->trigger === ProvisioningTriggerEnum::REVOCATION || (
                $locked->status !== ProvisioningAttemptStatusEnum::RUNNING
                && ! ($terminalQueueFailure && in_array($locked->status, [
                    ProvisioningAttemptStatusEnum::QUEUED,
                    ProvisioningAttemptStatusEnum::RETRY_SCHEDULED,
                ], true))
            )) {
                return null;
            }

            $status = $manualAction ? ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED
                : ProvisioningAttemptStatusEnum::FAILED;
            $isAccessReconciliation = $this->isAccessReconciliation($locked);
            $safeMetadata           = $this->safeMetadata($metadata);
            if ($isAccessReconciliation) {
                $safeMetadata = array_replace($safeMetadata, $locked->failure_metadata ?? []);
            }
            $locked->forceFill([
                'status'                    => $status,
                'retryable'                 => ! $manualAction,
                'failure_code'              => $exception->getCode() ? (string) $exception->getCode() : null,
                'failure_message'           => mb_substr($exception->getMessage(), 0, 1000),
                'failure_metadata'          => $safeMetadata,
                'failed_at'                 => now(),
                'manual_action_required_at' => $manualAction ? now() : null,
            ])->save();

            $enrollment = Enrollment::query()->lockForUpdate()->find($locked->enrollment_id);
            if (! $enrollment) {
                return null;
            }
            $data             = $enrollment->provisioning_data ?? [];
            $provider         = $locked->provider->value;
            $existingSequence = (int) data_get($data, "providers.{$provider}.attempt_sequence", 0);
            if ($locked->sequence < $existingSequence) {
                return null;
            }

            if ($isAccessReconciliation) {
                // The failed edit did not replace the last confirmed grant. Its evidence is still
                // needed for access display and any future revocation.
                data_set($data, "providers.{$provider}.attempt_sequence", $locked->sequence);
                data_set($data, 'reconciliation.status', $this->reconciliationStatus($locked->enrollment_id));
            } else {
                data_set($data, "providers.{$provider}", [
                    'status' => $manualAction
                        ? ProvisioningOutcomeStatusEnum::MANUAL_ACTION_REQUIRED->value
                        : ProvisioningOutcomeStatusEnum::FAILED->value,
                    'attempt_sequence' => $locked->sequence,
                    'last_error'       => mb_substr($exception->getMessage(), 0, 1000),
                ]);
                $enrollment->provisioning_status = $manualAction
                    ? ProvisioningStatusEnum::MANUAL_ACTION_REQUIRED
                    : ProvisioningStatusEnum::DEGRADED;
            }
            $enrollment->provisioning_data = $data;
            $enrollment->save();

            return $enrollment;
        });

        if ($enrollmentToSettle !== null) {
            $this->settleRevocationAfterProvisioning($enrollmentToSettle);
        }
    }

    /** @param array<string, mixed> $context */
    private function canQueueWindowRepair(Enrollment $enrollment, ProvisioningProviderEnum $provider, array $context): bool
    {
        $outcome      = data_get($enrollment->provisioning_data, "providers.{$provider->value}");
        $adapter      = $this->providers->resolve($provider);
        $capabilities = $adapter->capabilities();

        if (($context['status'] ?? null) !== EnrollmentStatusEnum::ACTIVE->value
            || ! $capabilities->window || ! $capabilities->idempotentGrant || ! $capabilities->reconciliation
            || ! is_array($outcome) || $outcome !== ($context['inspected_grant'] ?? null)
            || ($outcome['status'] ?? null)     !== ProvisioningOutcomeStatusEnum::SUCCESS->value
            || ! is_array($outcome['data'] ?? null) || $outcome['data'] === []
            || data_get($enrollment->provisioning_data, "revocation.providers.{$provider->value}.status") !== null
            || ! app(\App\Services\Enrollment\EnrollmentAccessState::class)->hasEffectiveAccess($enrollment)) {
            return false;
        }

        $window = app(\App\Services\Enrollment\AccessWindowResolver::class)->for($enrollment);

        return ($context['expected_window'] ?? null) === [
            'start' => $window->start?->toISOString(),
            'end'   => $window->end?->toISOString(),
        ];
    }

    private function hasActiveReconciliationConflict(Enrollment $enrollment, ProvisioningProviderEnum $provider): bool
    {
        return ProvisioningAttempt::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('provider', $provider->value)
            ->whereIn('status', [
                ProvisioningAttemptStatusEnum::QUEUED,
                ProvisioningAttemptStatusEnum::RUNNING,
                ProvisioningAttemptStatusEnum::RETRY_SCHEDULED,
            ])->exists();
    }

    /**
     * A refunded Enrollment may still have had an in-flight provisioning attempt
     * when it was refunded. Once it settles, queue the revocation that begin()
     * could not create while that attempt was active. A failed reconciliation can
     * leave its previous grant in place, so it must resume revocation too.
     */
    private function settleRevocationAfterProvisioning(Enrollment $enrollment): void
    {
        if (! $enrollment->hasIncompleteRevocation()) {
            return;
        }

        $revocations = app(EnrollmentRevocationService::class);
        $revocations->dispatchAttempts($revocations->retry($enrollment));
    }

    private function mergeManualProviderOutcome(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider,
        string $status,
        ?ProvisioningReference $reference
    ): void {
        $enrollment->refresh();
        $data = $enrollment->provisioning_data ?? [];
        data_set($data, "providers.{$provider->value}", [
            'status'           => $status,
            'attempt_sequence' => ((int) data_get($data, "providers.{$provider->value}.attempt_sequence", 0)) + 1,
            'data'             => $reference?->toArray() ?? [],
        ]);
        $enrollment->provisioning_data = $data;
        $this->resolveEnrollment($enrollment);
        $enrollment->save();
    }

    private function resolveEnrollment(Enrollment $enrollment): void
    {
        $planned = $enrollment->provisioning_plan['providers'] ?? [];

        // Lifecycle status stays as-is (payment granted ACTIVE); this method
        // only derives aggregate provisioning health.
        if ($planned !== [] && $enrollment->hasHealthyProvisioningOutcomes()) {
            $enrollment->provisioning_status = ProvisioningStatusEnum::HEALTHY;
        } elseif ($planned === []) {
            $enrollment->provisioning_status = ProvisioningStatusEnum::HEALTHY;
        } elseif ($this->hasUnreadyProvider($planned)) {
            $enrollment->provisioning_status = ProvisioningStatusEnum::MANUAL_ACTION_REQUIRED;
        } elseif ($this->hasFailedProvider($enrollment, $planned)) {
            $enrollment->provisioning_status = ProvisioningStatusEnum::DEGRADED;
        } else {
            $enrollment->provisioning_status = ProvisioningStatusEnum::IN_PROGRESS;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $references
     */
    private function canReconcileAccess(
        ProvisioningProvider $adapter,
        array $context,
        array $references
    ): bool {
        $supportedStatuses = [
            EnrollmentStatusEnum::ACTIVE->value,
            EnrollmentStatusEnum::SUSPENDED->value,
            EnrollmentStatusEnum::EXPIRED->value,
            EnrollmentStatusEnum::CANCELLED->value,
        ];

        return $adapter->capabilities()->reconciliation
            && in_array($context['status'] ?? null, $supportedStatuses, true)
            && $references !== [];
    }

    private function nextSequence(Enrollment $enrollment, ProvisioningProviderEnum $provider): int
    {
        $latestSequence = ProvisioningAttempt::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('provider', $provider->value)
            ->max('sequence');

        return ((int) $latestSequence) + 1;
    }

    private function initialReconciliationStatus(Enrollment $enrollment, bool $manualActionRequired): string
    {
        if (! $enrollment->hasRequiredProvisioningProviders()) {
            return 'not_applicable';
        }

        return $manualActionRequired ? 'manual_action_required' : 'in_progress';
    }

    /** @param array<int, array<string, mixed>> $planned */
    private function hasUnreadyProvider(array $planned): bool
    {
        foreach ($planned as $provider) {
            if (($provider['readiness'] ?? null) !== ProvisioningReadinessEnum::READY->value) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array<string, mixed>> $planned */
    private function hasFailedProvider(Enrollment $enrollment, array $planned): bool
    {
        foreach ($planned as $provider) {
            $status = data_get($enrollment->provisioning_data, "providers.{$provider['provider']}.status");
            if ($status === ProvisioningOutcomeStatusEnum::FAILED->value) {
                return true;
            }
        }

        return false;
    }

    private function isAccessReconciliation(ProvisioningAttempt $attempt): bool
    {
        return data_get($attempt->failure_metadata, 'kind') === 'access_reconciliation';
    }

    private function reconciliationStatus(int $enrollmentId): string
    {
        $statuses = ProvisioningAttempt::query()
            ->where('enrollment_id', $enrollmentId)
            ->where('failure_metadata->kind', 'access_reconciliation')
            ->latest('id')
            ->get()
            ->groupBy(fn (ProvisioningAttempt $attempt): string => $attempt->provider->value)
            ->map(fn (Collection $attempts): ProvisioningAttemptStatusEnum => $attempts->first()->status);

        if ($statuses->contains(fn (ProvisioningAttemptStatusEnum $status): bool => $status
            === ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ) {
            return 'manual_action_required';
        }

        if ($statuses->contains(fn (ProvisioningAttemptStatusEnum $status): bool => $status
            === ProvisioningAttemptStatusEnum::FAILED)
        ) {
            return 'failed';
        }

        if ($statuses->every(fn (ProvisioningAttemptStatusEnum $status): bool => $status
            === ProvisioningAttemptStatusEnum::SUCCEEDED)
        ) {
            return 'succeeded';
        }

        return 'in_progress';
    }

    /**
     * Persist the attempt's upstream context with secrets redacted.
     *
     * Previously only `http_status`, `endpoint` and `errorcode` survived an
     * allow-list, which is why a failed attempt could not be diagnosed from the
     * database at all: the response body, the Moodle function and the upstream
     * message were all dropped before the row was written. `redactSecrets()` keeps
     * everything except secret-bearing keys, so a field a provider adds later is
     * stored rather than silently discarded.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function safeMetadata(array $metadata): array
    {
        $safe = ProvisioningErrorContext::redactSecrets($metadata);

        // Keep validation errors flat (`field => message`) because the sanitizer
        // preserves the provider's nested `field => [messages]` shape, which the
        // diagnostics summary would otherwise render as an encoded JSON array.
        if (isset($metadata['validation_errors']) && is_array($metadata['validation_errors'])) {
            $safe['validation_errors'] = ProvisioningErrorContext::flattenValidationErrors($metadata['validation_errors']);
        }

        return $safe;
    }
}
