<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderPlacedEvent;
use App\Notifications\Customer\OrderPlacedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class SendOrderPlacedNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(OrderPlacedEvent $event): void
    {
        $order = $event->order->fresh(['customer']);

        if ($order?->customer === null) {
            return;
        }

        $order->customer->notify(new OrderPlacedNotification($order));
    }
}
