<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Actions\Notification\SendCustomerNotificationAction;
use App\Contracts\Notifications\CustomerNotificationContract;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes the in-app notification row after taking a dedupe claim.
 *
 * Laravel's built-in `database` channel cannot be claimed, which is why customer
 * notifications route through this channel instead: the claim and the insert
 * stay together, so a retried queued notification never writes two rows.
 */
final class CustomerDatabaseChannel
{
    public function __construct(
        private readonly SendCustomerNotificationAction $deliveries,
    ) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notification instanceof CustomerNotificationContract) {
            return;
        }

        $delivery = $this->deliveries->claim($notifiable, $notification, 'database');

        if ($delivery === null) {
            return;
        }

        try {
            $notifiable->notifications()->create([
                'id'   => (string) Str::uuid(),
                'type' => $notification::class,
                'data' => $notification->toDatabase($notifiable),
            ]);

            $this->deliveries->markSent($delivery);
        } catch (Throwable $exception) {
            $this->deliveries->markFailed($delivery, $exception->getMessage());

            throw $exception;
        }
    }
}
