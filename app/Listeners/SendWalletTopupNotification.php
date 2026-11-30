<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Wallet\WalletToppedUpEvent;
use App\Notifications\Customer\WalletTopupNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class SendWalletTopupNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(WalletToppedUpEvent $event): void
    {
        $payment = $event->payment->fresh(['customer']);

        if ($payment?->customer === null) {
            return;
        }

        $payment->customer->notify(new WalletTopupNotification($payment));
    }
}
