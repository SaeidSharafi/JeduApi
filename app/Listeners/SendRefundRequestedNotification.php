<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\RefundRequestedEvent;
use App\Notifications\Customer\RefundRequestedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class SendRefundRequestedNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(RefundRequestedEvent $event): void
    {
        $refund = $event->refund->loadMissing(['order.customer']);

        $customer = $refund->order?->customer;

        if ($customer === null) {
            return;
        }

        $customer->notify(new RefundRequestedNotification($refund));
    }
}
