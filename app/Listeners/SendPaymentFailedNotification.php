<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentFailedEvent;
use App\Notifications\Customer\PaymentFailedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class SendPaymentFailedNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(PaymentFailedEvent $event): void
    {
        $payment = $event->payment->fresh(['customer', 'order']);

        if ($payment === null || $payment->customer === null) {
            return;
        }

        $payment->customer->notify(new PaymentFailedNotification($payment));
    }
}
