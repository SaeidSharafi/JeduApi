<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Models\Enrollment;
use App\Models\Order;
use App\Notifications\Customer\ProvisioningDelayedNotification;
use App\Notifications\Customer\ProvisioningDelayedSmsNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Re-checks provisioning after the fact and tells the customer it is still in
 * progress. `db` runs at +15 minutes, `sms` at +60; both no-op when access is
 * already ready.
 */
final class NotifyProvisioningDelayedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly int $orderId,
        public readonly string $stage,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $order = Order::query()->with('customer')->find($this->orderId);

        if ($order?->customer === null) {
            return;
        }

        $delayed = Enrollment::query()
            ->where('order_id', $this->orderId)
            ->where('enrollment_status', EnrollmentStatusEnum::ACTIVE->value)
            ->where('provisioning_status', '!=', ProvisioningStatusEnum::HEALTHY->value)
            ->get();

        if ($delayed->isEmpty()) {
            return;
        }

        if ($this->stage === 'sms') {
            $order->customer->notify(new ProvisioningDelayedSmsNotification($order));

            return;
        }

        $delayed->each(fn (Enrollment $enrollment) => $order->customer->notify(
            new ProvisioningDelayedNotification($enrollment)
        ));
    }
}
