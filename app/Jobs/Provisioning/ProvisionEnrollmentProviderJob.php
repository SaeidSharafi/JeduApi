<?php

declare(strict_types=1);

namespace App\Jobs\Provisioning;

use App\Actions\Shop\Student\ForgetStudentQuizCacheAction;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\EnrollmentStatusEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Jobs\Middleware\ProviderRateLimit;
use App\Models\Enrollment;
use App\Models\ProvisioningAttempt;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\ProviderIdentityService;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ProvisionEnrollmentProviderJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $attemptId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 180, 600];
    }

    public function uniqueId(): string
    {
        return (string) $this->attemptId;
    }

    /**
     * Keep every LMS Eight call inside the provider's per-key budget.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new ProviderRateLimit()];
    }

    public function handle(
        ProvisioningAttemptService $attempts,
        ProvisioningProviderRegistry $providers,
        AccessWindowResolver $windows,
        ProviderIdentityService $identities,
    ): void {
        $attempt = $attempts->start($this->attemptId);
        if (! $attempt) {
            return;
        }

        try {
            $window   = $windows->for($attempt->enrollment);
            $provider = $providers->resolve($attempt->provider);
            $this->assertProfileRequirements($attempt->enrollment, $provider);
            $reconciling = $this->shouldReconcile($attempt, $provider);
            $identity    = $reconciling
                ? null
                : $this->recordResolvedIdentity($identities, $provider, $attempt->enrollment);
            $reference = $reconciling
                ? $provider->reconcileAccess($attempt->enrollment, $attempt->failure_metadata, $window, $attempt->correlation_id)
                : $provider->provision($attempt->enrollment, $window, $identity, $attempt->correlation_id);
            $grantsAccess = ! $reconciling
                || data_get($attempt->failure_metadata, 'requested_status') === EnrollmentStatusEnum::ACTIVE->value;
            $attempts->succeed($attempt, $reference, $grantsAccess && $provider->capabilities()->window ? $window : null);
            if ($grantsAccess) {
                $this->recordEstablishedIdentity($identities, $provider, $attempt->enrollment, $reference);
            }

            // A provisioning change flips the user's Moodle enrollments, so their
            // cached quiz list is stale until it is dropped.
            app(ForgetStudentQuizCacheAction::class)->handle($attempt->enrollment->customer_id);
        } catch (UnrecoverableProvisioningException $exception) {
            $attempts->fail($attempt, $exception, true, $exception->metaData);
            $this->fail($exception);
            throw $exception;
        } catch (RecoverableProvisioningException $exception) {
            $attempts->scheduleRetry($attempt);
            $retryAfter = $exception->metaData['retry_after'] ?? null;

            if ($retryAfter !== null) {
                // A rate limit is not a failure: wait exactly as long as the
                // provider asked instead of spending the job's retry budget.
                $this->release(max(1, (int) $retryAfter));

                return;
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($this->attempts() < $this->tries) {
                $attempts->scheduleRetry($attempt);
            } else {
                $attempts->fail($attempt, $exception, false,
                    property_exists($exception, 'metaData') ? $exception->metaData : []);
            }
            throw $exception;
        }
    }

    /**
     * A provider can only be called once every User field it needs is present.
     *
     * The learner identity is derived from these fields, so a blank field is a
     * manual fix, not something a retry can resolve.
     */
    private function assertProfileRequirements(Enrollment $enrollment, ProvisioningProvider $provider): void
    {
        $customer = $enrollment->customer;

        foreach ($provider->profileRequirements() as $field) {
            if (blank($customer?->{$field})) {
                throw new UnrecoverableProvisioningException(
                    __('messages.provisioning.profile_requirement_missing', ['field' => $field])
                );
            }
        }
    }

    /**
     * Resolve who the learner is at the provider and write that row before the
     * provider call, so even a failed attempt leaves one record with the key.
     */
    private function recordResolvedIdentity(
        ProviderIdentityService $identities,
        ProvisioningProvider $provider,
        Enrollment $enrollment,
    ): ?ProviderIdentityData {
        $providerKey = $provider->identityProvider();
        if ($providerKey === null) {
            return null;
        }

        $identity = $provider->resolveIdentity(
            $enrollment->customer,
            $identities->find($enrollment->customer, $providerKey),
        );
        if ($identity !== null) {
            $identities->record($enrollment->customer, $providerKey, $identity);
        }

        return $identity;
    }

    /**
     * The provider's own learner id is only known once it answered, so the row
     * is updated with it after a successful grant.
     */
    private function recordEstablishedIdentity(
        ProviderIdentityService $identities,
        ProvisioningProvider $provider,
        Enrollment $enrollment,
        ProvisioningReference $reference,
    ): void {
        $providerKey = $provider->identityProvider();
        if ($providerKey === null) {
            return;
        }

        $identity = $provider->identityFromReference($enrollment, $reference);
        if ($identity !== null) {
            $identities->record($enrollment->customer, $providerKey, $identity);
        }
    }

    private function shouldReconcile(ProvisioningAttempt $attempt, ProvisioningProvider $provider): bool
    {
        return data_get($attempt->failure_metadata, 'kind') === 'access_reconciliation'
            && $provider->capabilities()->reconciliation;
    }
}
