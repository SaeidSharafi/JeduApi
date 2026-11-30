<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Models\Enrollment;
use App\Models\Order;
use App\Notifications\Customer\AccessReadySmsNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one access-ready SMS per order after a short coalescing window.
 *
 * Unique per order, so several enrollments becoming ready at nearly the same
 * time still produce one message. The notification itself is also deduped.
 */
final class NotifyAccessReadyJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function handle(): void
    {
        $order = Order::query()->with('customer')->find($this->orderId);

        if ($order?->customer === null) {
            return;
        }

        $hasReadyEnrollment = Enrollment::query()
            ->where('order_id', $this->orderId)
            ->where('enrollment_status', EnrollmentStatusEnum::ACTIVE->value)
            ->where('provisioning_status', ProvisioningStatusEnum::HEALTHY->value)
            ->exists();

        if (! $hasReadyEnrollment) {
            return;
        }

        $order->customer->notify(new AccessReadySmsNotification($order));
    }
}
