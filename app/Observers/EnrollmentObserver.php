<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Events\EnrollmentAccessReadyEvent;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use App\Services\Enrollment\ProvisioningPlanResolver;
use Illuminate\Support\Str;

final readonly class EnrollmentObserver
{
    public function __construct(
        private ProvisioningPlanResolver $planResolver,
        private EnrollmentManagementPolicy $management,
    ) {}

    public function updated(Enrollment $enrollment): void
    {
        if (! $this->management->supportsManagedProvisioning($enrollment)
            || ! $enrollment->wasChanged('provisioning_status')
        ) {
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
        if (! $this->management->supportsManagedProvisioning($enrollment)) {
            return;
        }

        $plan                            = $this->planResolver->resolve($enrollment->productDeliveryOption()->firstOrFail());
        $enrollment->provisioning_plan   = $plan;
        $enrollment->provisioning_status = $plan['status'];
    }
}
