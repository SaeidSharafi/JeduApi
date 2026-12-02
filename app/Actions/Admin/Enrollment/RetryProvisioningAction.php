<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Validation\ValidationException;

final readonly class RetryProvisioningAction
{
    public function __construct(
        private ProvisioningPlanResolver $planResolver,
        private ProvisioningAttemptService $attemptService,
    ) {}

    /**
     * Execute the action.
     *
     * @return array{message: string, providers: array<int, string>}
     */
    public function handle(Enrollment $enrollment, ?string $provider = null): array
    {
        // Retry eligibility is owned by the provisioning state, not the
        // lifecycle status: an enrollment may be retried while it has failed
        // providers or when provisioning was never attempted.
        if ($enrollment->provisioning_data === null) {
            $dispatchedProviders = $this->dispatchAllRequiredProviders($enrollment, $provider);

            return [
                'message'   => __('messages.enrollments.initial_provisioning_dispatched', ['count' => count($dispatchedProviders)]),
                'providers' => $dispatchedProviders,
            ];
        }

        $failedProviders = $this->getFailedProviders($enrollment);
        if ($provider !== null) {
            if (! in_array($provider, $failedProviders, true)) {
                throw ValidationException::withMessages([
                    'provider' => __('messages.enrollments.no_failed_providers'),
                ]);
            }
            $failedProviders = [$provider];
        }

        if (empty($failedProviders)) {
            throw ValidationException::withMessages([
                'provisioning_data' => __('messages.enrollments.no_failed_providers'),
            ]);
        }

        $dispatchedProviders = $this->dispatchProvisioningJobs($enrollment, $failedProviders);

        return [
            'message'   => __('messages.enrollments.retry_dispatched', ['count' => count($dispatchedProviders)]),
            'providers' => $dispatchedProviders,
        ];
    }

    /**
     * Get failed providers from provisioning_data.
     *
     * @return array<int, string>
     */
    private function getFailedProviders(Enrollment $enrollment): array
    {
        $provisioningData = $enrollment->provisioning_data ?? [];
        $providers        = $provisioningData['providers'] ?? [];

        $failed = [];
        foreach ($providers as $key => $providerData) {
            if (is_array($providerData) && in_array($providerData['status'] ?? null, [
                'failed',
                'manual_action_required',
            ], true)) {
                $failed[] = $key;
            }
        }

        return $failed;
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
    private function dispatchAllRequiredProviders(Enrollment $enrollment, ?string $provider = null): array
    {
        $dispatched       = [];
        $plannedProviders = $this->plannedProviders($enrollment)
            ->pluck('provider');
        if ($provider !== null) {
            $plannedProviders = $plannedProviders->filter(fn (string $planned): bool => $planned === $provider);
        }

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
