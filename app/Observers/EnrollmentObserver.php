<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Events\EnrollmentAccessReadyEvent;
use App\Models\Enrollment;
use App\Services\Enrollment\ProvisioningPlanResolver;
use Illuminate\Support\Str;

final readonly class EnrollmentObserver
{
    public function __construct(private ProvisioningPlanResolver $planResolver) {}

    public function updated(Enrollment $enrollment): void
    {
        if ($enrollment->product_delivery_option_id === null || ! $enrollment->wasChanged('provisioning_status')) {
            return;
        }

        if ($enrollment->provisioning_status  !== ProvisioningStatusEnum::HEALTHY
            || $enrollment->enrollment_status !== EnrollmentStatusEnum::ACTIVE
        ) {
            return;
        }

        EnrollmentAccessReadyEvent::dispatch($enrollment);
    }

    public function creating(Enrollment $enrollment): void
    {
        $enrollment->uuid = (string) Str::uuid7();
        if ($enrollment->isHistorical()) {
            return;
        }

        $plan                            = $this->planResolver->resolve($enrollment->productDeliveryOption()->firstOrFail());
        $enrollment->provisioning_plan   = $plan;
        $enrollment->provisioning_status = $plan['status'];
    }
}
