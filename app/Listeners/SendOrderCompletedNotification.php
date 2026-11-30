<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\Order\OrderStatusEnum;
use App\Events\OrderStatusUpdatedEvent;
use App\Notifications\Customer\OrderCompletedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Announces a completed order, however it completed.
 *
 * Both the automatic path (OrderStatusService) and the admin confirmation
 * (UpdateOrderAction) dispatch `OrderStatusUpdatedEvent`, so one listener
 * covers both and the per-order dedupe key prevents a double send.
 */
final class SendOrderCompletedNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(OrderStatusUpdatedEvent $event): void
    {
        $order = $event->order->fresh(['customer']);

        if ($order === null || $order->status !== OrderStatusEnum::COMPLETED) {
            return;
        }

        $customer = $order->customer;

        if ($customer === null) {
            return;
        }

        $customer->notify(new OrderCompletedNotification($order));
    }
}
