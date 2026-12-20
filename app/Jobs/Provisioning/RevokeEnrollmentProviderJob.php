<?php

declare(strict_types=1);

namespace App\Jobs\Provisioning;

use App\Actions\Shop\Student\ForgetStudentQuizCacheAction;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\ProvisioningAttempt;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use App\Services\Provisioning\EnrollmentRevocationService;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Revokes one provider's external access for a single Enrollment.
 *
 * Mirrors ProvisionEnrollmentProviderJob's retry semantics but writes its
 * outcome through EnrollmentRevocationService, which owns the revocation state
 * machine instead of the provisioning-health projection.
 */
final class RevokeEnrollmentProviderJob implements ShouldBeUnique, ShouldQueue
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
        return 'revocation:'.$this->attemptId;
    }

    public function handle(
        ProvisioningAttemptService $attempts,
        ProvisioningProviderRegistry $providers,
        EnrollmentRevocationService $revocations,
        ?EnrollmentManagementPolicy $management = null,
    ): void {
        $management ??= app(EnrollmentManagementPolicy::class);
        $attempt = $attempts->start($this->attemptId);
        if (! $attempt) {
            return;
        }

        if (! $management->supportsManagedProvisioning($attempt->enrollment)) {
            $revocations->fail(
                $attempt,
                new UnrecoverableProvisioningException(__('messages.provisioning.revocation_not_supported')),
                true,
            );

            return;
        }

        $adapter = $providers->resolve($attempt->provider);
        if (! $adapter->capabilities()->revocation) {
            $exception = new UnrecoverableProvisioningException(
                __('messages.provisioning.revocation_not_supported')
            );
            $revocations->fail($attempt, $exception, true);

            return;
        }

        try {
            $revocations->succeed($attempt, $adapter->revoke($attempt->enrollment, $attempt->correlation_id));

            // Revocation removes the user's Moodle access, so the cached quiz list
            // must drop rather than wait out its fresh window.
            app(ForgetStudentQuizCacheAction::class)->handle($attempt->enrollment->customer_id);
        } catch (UnrecoverableProvisioningException $exception) {
            $revocations->fail($attempt, $exception, true, $exception->metaData);
            $this->fail($exception);

            throw $exception;
        } catch (Throwable $exception) {
            if ($this->attempts() < $this->tries) {
                $revocations->scheduleRetry($attempt);
                if ($exception instanceof RecoverableProvisioningException && isset($exception->metaData['retry_after'])) {
                    $this->release(max(1, (int) $exception->metaData['retry_after']));

                    return;
                }
            } else {
                $revocations->fail($attempt, $exception, false,
                    property_exists($exception, 'metaData') ? $exception->metaData : []);
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $attempt = ProvisioningAttempt::query()->find($this->attemptId);
        if ($attempt === null) {
            return;
        }

        $exception ??= new RuntimeException('Revocation job failed before it could record an outcome.');
        app(EnrollmentRevocationService::class)->fail(
            $attempt,
            $exception,
            metadata: property_exists($exception, 'metaData') ? $exception->metaData : [],
            terminalQueueFailure: true,
        );
    }
}
