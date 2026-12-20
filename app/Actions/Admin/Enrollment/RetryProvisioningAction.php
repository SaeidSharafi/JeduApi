<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Validation\ValidationException;

final readonly class RetryProvisioningAction
{
    public function __construct(
        private ProvisioningPlanResolver $planResolver,
        private ProvisioningAttemptService $attemptService,
        private EnrollmentManagementPolicy $management,
    ) {}

    /**
     * Execute the action.
     *
     * @return array{message: string, providers: array<int, string>}
     */
    public function handle(Enrollment $enrollment, ?string $provider = null): array
    {
        $this->assertSupportsManagedProvisioning($enrollment);

        // Retry eligibility is based on the exact planned provider set acted on below.
        $dispatchableProviderKeys = $enrollment->dispatchableProviderKeys();
        if ($dispatchableProviderKeys === []
            || ($provider !== null && ! in_array($provider, $dispatchableProviderKeys, true))) {
            $field = $provider === null ? 'provisioning_data' : 'provider';
            throw ValidationException::withMessages([
                $field => __('messages.enrollments.no_failed_providers'),
            ]);
        }

        $targetProviders = $provider === null ? $dispatchableProviderKeys : [$provider];

        if ($enrollment->provisioning_data === null) {
            $dispatchedProviders = $this->dispatchAllRequiredProviders($enrollment, $targetProviders);

            return [
                'message'   => __('messages.enrollments.initial_provisioning_dispatched', ['count' => count($dispatchedProviders)]),
                'providers' => $dispatchedProviders,
            ];
        }

        $dispatchedProviders = $this->dispatchProvisioningJobs($enrollment, $targetProviders);

        return [
            'message'   => __('messages.enrollments.retry_dispatched', ['count' => count($dispatchedProviders)]),
            'providers' => $dispatchedProviders,
        ];
    }

    private function assertSupportsManagedProvisioning(Enrollment $enrollment): void
    {
        if (! $this->management->supportsManagedProvisioning($enrollment)) {
            throw ValidationException::withMessages([
                'product_delivery_option_id' => 'Provisioning retries require a live product delivery option.',
            ]);
        }
    }

    /**
     * Dispatch provisioning jobs for failed providers.
     *
     * @param  array<int, string>  $failedProviders
     * @return array<int, string>
     */
    private function dispatchProvisioningJobs(Enrollment $enrollment, array $failedProviders): array
    {
        $dispatched       = [];
        $plannedProviders = $this->plannedProviders($enrollment)
            ->pluck('provider')
            ->all();

        foreach ($failedProviders as $provider) {
            if (! in_array($provider, $plannedProviders, true)) {
                continue;
            }

            if ($provider === 'ims') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::IMS);
                $dispatched[] = 'ims';
            } elseif ($provider === 'moodle') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::MOODLE);
                $dispatched[] = 'moodle';
            } elseif ($provider === 'lms_eight') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::LMS_EIGHT);
                $dispatched[] = 'lms_eight';
            } elseif ($provider === 'spotplayer') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::SPOTPLAYER);
                $dispatched[] = 'spotplayer';
            } elseif ($provider === 'skyroom') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::SKYROOM);
                $dispatched[] = 'skyroom';
            } elseif ($provider === 'moodle_quiz') {
                $this->dispatchProvider($enrollment, ProvisioningProviderEnum::MOODLE_QUIZ);
                $dispatched[] = 'moodle_quiz';
            }
        }

        return $dispatched;
    }

    /**
     * Dispatch all required provisioning jobs (for null provisioning_data case).
     *
     * This handles the edge case where provisioning was never attempted
     * (queue failure, event listener crash, etc.).
     *
     * @return array<int, string>
     */
    private function dispatchAllRequiredProviders(Enrollment $enrollment, array $dispatchableProviderKeys): array
    {
        $dispatched       = [];
        $plannedProviders = collect($dispatchableProviderKeys);

        if ($plannedProviders->contains('ims')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::IMS);
            $dispatched[] = 'ims';
        }

        if ($plannedProviders->contains('moodle')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::MOODLE);
            $dispatched[] = 'moodle';
        }

        if ($plannedProviders->contains('lms_eight')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::LMS_EIGHT);
            $dispatched[] = 'lms_eight';
        }

        if ($plannedProviders->contains('spotplayer')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::SPOTPLAYER);
            $dispatched[] = 'spotplayer';
        }

        if ($plannedProviders->contains('skyroom')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::SKYROOM);
            $dispatched[] = 'skyroom';
        }

        if ($plannedProviders->contains('moodle_quiz')) {
            $this->dispatchProvider($enrollment, ProvisioningProviderEnum::MOODLE_QUIZ);
            $dispatched[] = 'moodle_quiz';
        }

        return $dispatched;
    }

    private function dispatchProvider(Enrollment $enrollment, ProvisioningProviderEnum $provider): void
    {
        $attempt = $this->attemptService->queue(
            $enrollment,
            ProvisioningTriggerEnum::RETRY,
            auth('staff')->id(),
            $provider,
        );
        ProvisionEnrollmentProviderJob::dispatch($attempt->id);
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{provider: string, readiness: string}>
     */
    private function plannedProviders(Enrollment $enrollment): \Illuminate\Support\Collection
    {
        $plan = $enrollment->provisioning_plan;
        if (is_array($plan) && array_key_exists('version', $plan)) {
            return collect($plan['providers'] ?? []);
        }

        $resolvedPlan = $this->planResolver->resolve($enrollment->productDeliveryOption);

        return collect($resolvedPlan['providers']);
    }
}
