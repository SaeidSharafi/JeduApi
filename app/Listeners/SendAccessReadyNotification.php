<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\EnrollmentAccessReadyEvent;
use App\Jobs\Notifications\NotifyAccessReadyJob;
use App\Notifications\Customer\AccessReadyNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class SendAccessReadyNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(EnrollmentAccessReadyEvent $event): void
    {
        $enrollment = $event->enrollment->fresh(['customer']);

        if ($enrollment?->customer === null) {
            return;
        }

        $enrollment->customer->notify(new AccessReadyNotification($enrollment));

        NotifyAccessReadyJob::dispatch((int) $enrollment->order_id)->delay(now()->addMinutes(2));
    }
}
