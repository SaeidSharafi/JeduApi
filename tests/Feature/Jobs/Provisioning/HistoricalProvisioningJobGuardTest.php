<?php

declare(strict_types=1);

use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProvisioningAttempt;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\ProviderIdentityService;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;

mutates(ProvisionEnrollmentProviderJob::class);

it('stops a stale provisioning job for a saved-course enrollment before resolving a provider', function (): void {
    $order = Order::factory()->create();
    $item  = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => 'Saved provisioning course',
        'sku'                        => 'saved-provisioning-course',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'             => 'Saved provisioning course',
            'short_name'       => 'Saved provisioning',
            'uuid'             => 'saved-provisioning-course',
            'price'            => 1000,
            'delivery_method'  => 'lms_moodle',
            'fulfillment_type' => 'online_service',
            'details_json'     => ['moodle_course_id' => 22],
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $order->customer_id,
        'product_delivery_option_id' => null,
    ]);
    $attempt = ProvisioningAttempt::query()->create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::MOODLE,
        'trigger'       => ProvisioningTriggerEnum::PAYMENT,
        'status'        => ProvisioningAttemptStatusEnum::QUEUED,
        'sequence'      => 1,
        'retryable'     => true,
        'queued_at'     => now(),
    ]);
    $providers = $this->mock(ProvisioningProviderRegistry::class);
    $providers->shouldNotReceive('resolve');

    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        app(ProvisioningAttemptService::class),
        $providers,
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    );

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED);
});
