<?php

declare(strict_types=1);

namespace App\Console\Commands\Provisioning;

use App\Actions\Admin\Enrollment\ManualProvisioningRecoveryAction;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningReadinessEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentManagementPolicy;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Re-plans and re-provisions enrollments that were deferred while a provider
 * was unavailable.
 *
 * Purchases of a provider-backed delivery method grant local entitlement
 * immediately; the external enrollment only happens once the provider is
 * configured. This command is the bulk counterpart of the per-enrollment admin
 * rebuild + retry: it re-resolves the plan (so a stale `disabled` readiness
 * snapshot becomes `ready`), rebuilds the stored plan when it changed, then
 * queues and dispatches a retry attempt per enrollment.
 *
 * Enrollments whose provider is still not ready are skipped, never dispatched.
 */
final class BackfillProviderEnrollmentsCommand extends Command
{
    /**
     * Providers that own a delivery method, which is what scopes the scan.
     * IMS and the Moodle quiz are plan entries keyed off details, not delivery
     * methods, so a delivery-method scan cannot select them.
     *
     * @var array<string, DeliveryMethodEnum>
     */
    private const DELIVERY_METHODS = [
        'moodle'     => DeliveryMethodEnum::LMS_MOODLE,
        'lms_eight'  => DeliveryMethodEnum::LMS_EIGHT,
        'spotplayer' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
        'skyroom'    => DeliveryMethodEnum::LIVE_SESSION_SKYROOM,
    ];

    protected $signature = 'provisioning:backfill
        {provider : Delivery-method provider to re-provision (moodle, lms_eight, spotplayer, skyroom)}
        {--dry-run : Report the outcome without rebuilding plans or dispatching jobs}
        {--limit=500 : Maximum number of enrollments to inspect}';

    protected $description = 'Rebuild the provisioning plan and re-provision enrollments deferred while a provider was unavailable';

    public function handle(
        ProvisioningPlanResolver $plans,
        ProvisioningAttemptService $attempts,
        ManualProvisioningRecoveryAction $recovery,
        EnrollmentManagementPolicy $management,
    ): int {
        $providerName = (string) $this->argument('provider');
        $method       = self::DELIVERY_METHODS[$providerName] ?? null;
        $provider     = ProvisioningProviderEnum::tryFrom($providerName);

        if ($method === null || $provider === null) {
            $this->error(sprintf(
                'Unsupported provider [%s]. Supported providers: %s.',
                $providerName,
                implode(', ', array_keys(self::DELIVERY_METHODS)),
            ));

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit  = max(1, (int) $this->option('limit'));

        $enrollments = $this->enrollmentsFor($method, $limit);

        $dispatched         = 0;
        $wouldDispatch      = 0;
        $notReady           = 0;
        $alreadyProvisioned = 0;
        $notApplicable      = 0;

        foreach ($enrollments as $enrollment) {
            if (! $management->supportsManagedProvisioning($enrollment)) {
                $notApplicable++;

                continue;
            }

            if ($this->alreadyProvisioned($enrollment, $provider)) {
                $alreadyProvisioned++;

                continue;
            }

            $plan    = $plans->resolve($enrollment->productDeliveryOption);
            $planned = $this->plannedProvider($plan['providers'] ?? [], $provider);

            if ($planned === null) {
                $notApplicable++;

                continue;
            }

            if (($planned['readiness'] ?? null) !== ProvisioningReadinessEnum::READY->value) {
                $notReady++;

                continue;
            }

            if ($dryRun) {
                $wouldDispatch++;

                continue;
            }

            $this->rebuildPlanWhenChanged($enrollment, $planned, $provider, $recovery);

            $attempt = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY, provider: $provider);
            ProvisionEnrollmentProviderJob::dispatch($attempt->id);

            $dispatched++;
        }

        $this->report($provider, $method, $enrollments->count(), [
            'dispatched'          => $dispatched,
            'would_dispatch'      => $wouldDispatch,
            'not_ready'           => $notReady,
            'already_provisioned' => $alreadyProvisioned,
            'not_applicable'      => $notApplicable,
        ], $dryRun);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Enrollment>
     */
    private function enrollmentsFor(DeliveryMethodEnum $method, int $limit): Collection
    {
        return Enrollment::query()
            ->where('enrollment_status', EnrollmentStatusEnum::ACTIVE->value)
            ->whereHas('productDeliveryOption', fn ($query) => $query->where('delivery_method', $method->value))
            ->with('productDeliveryOption.product')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    private function alreadyProvisioned(Enrollment $enrollment, ProvisioningProviderEnum $provider): bool
    {
        $status = data_get($enrollment->provisioning_data, "providers.{$provider->value}.status");

        return in_array($status, [
            ProvisioningOutcomeStatusEnum::SUCCESS->value,
            ProvisioningOutcomeStatusEnum::WAIVED->value,
        ], true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $providers
     * @return array<string, mixed>|null
     */
    private function plannedProvider(array $providers, ProvisioningProviderEnum $provider): ?array
    {
        return collect($providers)->firstWhere('provider', $provider->value);
    }

    /**
     * @param  array<string, mixed>  $planned
     */
    private function rebuildPlanWhenChanged(
        Enrollment $enrollment,
        array $planned,
        ProvisioningProviderEnum $provider,
        ManualProvisioningRecoveryAction $recovery,
    ): void {
        $stored = $this->plannedProvider($enrollment->provisioning_plan['providers'] ?? [], $provider);

        if ($stored === $planned) {
            return;
        }

        $recovery->applyAsSystem($enrollment);
    }

    /**
     * @param  array{dispatched: int, would_dispatch: int, not_ready: int, already_provisioned: int, not_applicable: int}  $counts
     */
    private function report(
        ProvisioningProviderEnum $provider,
        DeliveryMethodEnum $method,
        int $inspected,
        array $counts,
        bool $dryRun,
    ): void {
        $this->info("Provider [{$provider->value}] on delivery method [{$method->value}]: inspected {$inspected} active enrollment(s).");

        if ($counts['already_provisioned'] > 0) {
            $this->line("  already provisioned: {$counts['already_provisioned']}");
        }

        if ($counts['not_applicable'] > 0) {
            $this->line("  provider not part of the plan: {$counts['not_applicable']}");
        }

        if ($counts['not_ready'] > 0) {
            $this->warn("  skipped, provider not ready (enable and configure it first): {$counts['not_ready']}");
        }

        if ($dryRun) {
            $this->info("Dry run: {$counts['would_dispatch']} enrollment(s) would be rebuilt and re-provisioned.");

            return;
        }

        $this->info("Dispatched {$counts['dispatched']} provisioning retry attempt(s).");
    }
}
