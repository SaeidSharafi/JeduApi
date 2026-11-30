<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Events\OrderStatusUpdatedEvent;
use App\Notifications\Customer\OrderCancelledNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the customer when the shop closed their order, not when they cancelled
 * it themselves. The event carries every status change, so the filter is exact.
 */
final class SendOrderCancelledNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(OrderStatusUpdatedEvent $event): void
    {
        $order = $event->order->fresh(['customer']);

        if ($order?->customer === null || $order->status !== OrderStatusEnum::CANCELLED) {
            return;
        }

        $reason = $order->cancelled_reason;

        if (! in_array($reason, [OrderCancellationReasonEnum::SYSTEM, OrderCancellationReasonEnum::ADMIN], true)) {
            return;
        }

        $order->customer->notify(new OrderCancelledNotification($order));
    }
}
