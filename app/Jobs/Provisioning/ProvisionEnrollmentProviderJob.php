<?php

declare(strict_types=1);

namespace App\Jobs\Provisioning;

use App\Actions\Shop\Student\ForgetStudentQuizCacheAction;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProvisioningAttempt;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\AccessWindow;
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

    public function handle(
        ProvisioningAttemptService $attempts,
        ProvisioningProviderRegistry $providers,
        AccessWindowResolver $windows,
    ): void {
        $attempt = $attempts->start($this->attemptId);
        if (! $attempt) {
            return;
        }

        try {
            $window   = $windows->for($attempt->enrollment);
            $provider = $providers->resolve($attempt->provider);
            $this->assertProfileRequirements($attempt->enrollment, $provider);
            $reference = $this->reconcileOrProvision($attempt, $provider, $window);
            $attempts->succeed($attempt, $reference, $window);

            // A provisioning change flips the user's Moodle enrollments, so their
            // cached quiz list is stale until it is dropped.
            app(ForgetStudentQuizCacheAction::class)->handle($attempt->enrollment->customer_id);
        } catch (UnrecoverableProvisioningException $exception) {
            $attempts->fail($attempt, $exception, true, $exception->metaData);
            $this->fail($exception);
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

    private function reconcileOrProvision(
        ProvisioningAttempt $attempt,
        ProvisioningProvider $provider,
        AccessWindow $window,
    ): ProvisioningReference {
        if ($this->shouldReconcile($attempt, $provider)) {
            return $provider->reconcileAccess($attempt->enrollment, $attempt->failure_metadata, $window);
        }

        return $provider->provision($attempt->enrollment, $window);
    }

    private function shouldReconcile(ProvisioningAttempt $attempt, ProvisioningProvider $provider): bool
    {
        return data_get($attempt->failure_metadata, 'kind') === 'access_reconciliation'
            && $provider->capabilities()->reconciliation;
    }
}
