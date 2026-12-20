<?php

declare(strict_types=1);

use App\Actions\Admin\Enrollment\RetryProvisioningAction;
use App\Enums\EnrollmentStatusEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProvisioningAttempt;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

mutates(RetryProvisioningAction::class);

it('rejects historical retries without queuing a provider or recording an attempt', function (): void {
    Queue::fake();
    $customer = User::factory()->create();
    $order    = Order::factory()->create([
        'customer_id'            => $customer->id,
        'customer_email'         => $customer->email,
        'customer_phone'         => $customer->phone,
        'customer_first_name'    => $customer->first_name,
        'customer_last_name'     => $customer->last_name,
        'customer_snapshot_json' => $customer->toArray(),
    ]);
    $item = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => 'Legacy retry course',
        'sku'                        => 'legacy-retry-1',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'              => 'Legacy retry course',
            'short_name'        => 'Legacy retry',
            'delivery_method'   => 'lms_moodle',
            'fulfillment_type'  => 'online_service',
            'price'             => 1000,
            'details_json'      => ['moodle_course_id' => 77],
            'legacy_product_id' => 77,
            'uuid'              => 'legacy-retry-course-77',
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $customer->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => ['version' => 1, 'providers' => [[
            'provider'   => 'moodle',
            'applicable' => true,
            'readiness'  => 'ready',
        ]], 'status' => 'degraded'],
        'provisioning_data' => ['providers' => ['moodle' => ['status' => 'failed']]],
    ]);

    expect(fn () => app(RetryProvisioningAction::class)->handle($enrollment))
        ->toThrow(ValidationException::class);

    Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    expect(ProvisioningAttempt::query()->where('enrollment_id', $enrollment->id)->exists())->toBeFalse();
});
