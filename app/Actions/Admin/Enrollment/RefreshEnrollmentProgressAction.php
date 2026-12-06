<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Data\Admin\Enrollment\EnrollmentProgressRefreshData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Jobs\Provisioning\SyncLmsEightProgressJob;
use App\Models\Enrollment;
use Illuminate\Validation\ValidationException;

/**
 * Force a progress refresh for a support request.
 *
 * This bypasses the panel's short throttle deliberately; the job itself keeps
 * the provider's rate limit, retries and "results unavailable" behaviour.
 */
final readonly class RefreshEnrollmentProgressAction
{
    public function handle(Enrollment $enrollment): EnrollmentProgressRefreshData
    {
        if ($enrollment->productDeliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_EIGHT) {
            throw ValidationException::withMessages([
                'enrollment' => __('messages.enrollment.progress_refresh_unsupported'),
            ]);
        }

        dispatch(new SyncLmsEightProgressJob($enrollment->id));

        return new EnrollmentProgressRefreshData(
            message: __('messages.enrollment.progress_refresh_dispatched'),
            provider: ProvisioningProviderEnum::LMS_EIGHT,
        );
    }
}
