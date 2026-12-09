<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\Payment\PaymentPurposeEnum;
use App\Events\PaymentCompletedEvent;
use App\Notifications\Customer\OrderRegisteredNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Texts the customer when the order is complete without any payment.
 *
 * A free order (amount zero) has nothing for `payment_received` to report — its
 * wording claims money — so it gets this SMS instead. Bank transfers are left
 * alone deliberately: the money has not arrived, and that flow is not settled
 * yet (checkout still auto-completes it).
 */
final class SendOrderRegisteredNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(PaymentCompletedEvent $event): void
    {
        $payment = $event->payment;

        if ($payment->purpose !== PaymentPurposeEnum::ORDER) {
            return;
        }

        if ((int) $payment->amount > 0) {
            return;
        }

        $payment->loadMissing(['order.customer']);

        $order    = $payment->order;
        $customer = $order?->customer;

        if ($order === null || $customer === null) {
            return;
        }

        $customer->notify(new OrderRegisteredNotification($payment, $order));
    }
}
