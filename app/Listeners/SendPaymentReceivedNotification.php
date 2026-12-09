<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentPurposeEnum;
use App\Events\PaymentCompletedEvent;
use App\Notifications\Customer\PaymentReceivedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the customer an online payment landed.
 *
 * Bank transfers are excluded by decision: nothing has been received yet, so
 * `SendOrderRegisteredNotification` sends the registered-order message instead
 * (and the confirmation SMS follows when the order completes). Free orders have
 * no payment to report and take the same registered-order path. The queued
 * listener runs after the synchronous status listener, so it reads the order
 * already updated by the payment.
 */
final class SendPaymentReceivedNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(PaymentCompletedEvent $event): void
    {
        $payment = $event->payment;

        if ($payment->purpose !== PaymentPurposeEnum::ORDER
            || $payment->method === PaymentMethodEnum::BANK_TRANSFER
            || (int) $payment->amount <= 0
        ) {
            return;
        }

        $payment->loadMissing(['order.customer']);

        $order    = $payment->order;
        $customer = $order?->customer;

        if ($order === null || $customer === null) {
            return;
        }

        $customer->notify(new PaymentReceivedNotification($payment, $order));
    }
}
