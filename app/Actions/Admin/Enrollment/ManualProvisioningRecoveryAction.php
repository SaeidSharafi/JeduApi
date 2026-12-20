<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Admin\Enrollment\ManualProvisioningResolutionData;
use App\Data\Admin\Enrollment\ManualProvisioningWaiverData;
use App\Data\Admin\Enrollment\ProvisioningPlanPreviewData;
use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningReferenceFactory;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class ManualProvisioningRecoveryAction
{
    public function __construct(
        private ProvisioningPlanResolver $plans,
        private ProvisioningAttemptService $attempts,
        private EnrollmentManagementPolicy $management,
    ) {}

    public function resolve(Enrollment $enrollment, ManualProvisioningResolutionData $data, int $staffId): Enrollment
    {
        $this->assertSupportsManagedProvisioning($enrollment);
        $this->assertProvider($enrollment, $data->provider);
        $reference = $this->reference($data->provider, array_replace($data->references, [
            'provisioned_at' => now()->toISOString(),
        ]));
        $this->attempts->manuallyResolve($enrollment, $data->provider, $reference, $data->reason, $staffId);

        return $this->freshEnrollment($enrollment);
    }

    public function waive(Enrollment $enrollment, ManualProvisioningWaiverData $data, int $staffId): Enrollment
    {
        $this->assertSupportsManagedProvisioning($enrollment);
        $this->assertProvider($enrollment, $data->provider);
        $this->attempts->waive($enrollment, $data->provider, $data->reason, $staffId);

        return $this->freshEnrollment($enrollment);
    }

    public function preview(Enrollment $enrollment): ProvisioningPlanPreviewData
    {
        $this->assertSupportsManagedProvisioning($enrollment);

        $next    = $this->plans->resolve($enrollment->productDeliveryOption);
        $current = collect($enrollment->provisioning_plan['providers'] ?? [])->keyBy('provider');
        $rebuilt = collect($next['providers'])->keyBy('provider');

        return new ProvisioningPlanPreviewData(
            (int) ($enrollment->provisioning_plan['version'] ?? 1),
            ((int) ($enrollment->provisioning_plan['version'] ?? 1)) + 1,
            $rebuilt->keys()->diff($current->keys())->values()->all(),
            $current->keys()->diff($rebuilt->keys())->values()->all(),
            $rebuilt->keys()->intersect($current->keys())->filter(fn (string $key): bool => $rebuilt[$key] !== $current[$key])->values()->all(),
        );
    }

    public function apply(Enrollment $enrollment, bool $confirm, int $staffId): Enrollment
    {
        $this->assertSupportsManagedProvisioning($enrollment);

        if (! $confirm) {
            throw ValidationException::withMessages(['confirm' => 'Plan rebuild confirmation is required.']);
        }

        return $this->rebuild($enrollment, $staffId);
    }

    /**
     * Rebuild the plan outside an admin request.
     *
     * Used by the bulk re-provisioning command so a provider that became
     * available later flips the stored readiness snapshot to `ready` before the
     * retry runs — without a rebuild the enrollment never reaches a healthy
     * outcome, because health is read from the snapshot.
     */
    public function applyAsSystem(Enrollment $enrollment): Enrollment
    {
        $this->assertSupportsManagedProvisioning($enrollment);

        return $this->rebuild($enrollment, null);
    }

    private function assertSupportsManagedProvisioning(Enrollment $enrollment): void
    {
        if (! $this->management->supportsManagedProvisioning($enrollment)) {
            throw ValidationException::withMessages([
                'product_delivery_option_id' => 'Provisioning changes require a live product delivery option.',
            ]);
        }
    }

    private function rebuild(Enrollment $enrollment, ?int $staffId): Enrollment
    {
        $next                 = $this->plans->resolve($enrollment->productDeliveryOption);
        $old                  = $enrollment->provisioning_plan;
        $data                 = $enrollment->provisioning_data ?? [];
        $history              = $data['plan_history']          ?? [];
        $history[]            = ['version' => $old['version'] ?? 1, 'plan' => $old, 'staff_id' => $staffId, 'applied_at' => now()->toISOString()];
        $data['plan_history'] = $history;
        $next['version']      = ((int) ($old['version'] ?? 1)) + 1;
        $enrollment->forceFill(['provisioning_plan' => $next, 'provisioning_data' => $data]);
        $this->attempts->recalculate($enrollment);
        $enrollment->save();

        return $this->freshEnrollment($enrollment);
    }

    private function assertProvider(Enrollment $enrollment, ProvisioningProviderEnum $provider): void
    {
        if (! collect($enrollment->provisioning_plan['providers'] ?? [])->contains(fn (array $item): bool => ($item['provider'] ?? null) === $provider->value && ($item['applicable'] ?? false) === true)) {
            throw ValidationException::withMessages(['provider' => 'The provider is not part of the canonical enrollment plan.']);
        }
    }

    /**
     * The provider's own reference type owns the field list and rejects a
     * payload that lost a required identifier.
     *
     * @param  array<string, mixed>  $references
     */
    private function reference(ProvisioningProviderEnum $provider, array $references): ProvisioningReference
    {
        try {
            return ProvisioningReferenceFactory::fromArray($provider, $references);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['references' => 'Provider-specific canonical references are required.']);
        }
    }

    private function freshEnrollment(Enrollment $enrollment): Enrollment
    {
        return $enrollment->fresh(['order.items.vendor', 'order.payments', 'customer', 'productDeliveryOption', 'orderItem.vendor']);
    }
}
