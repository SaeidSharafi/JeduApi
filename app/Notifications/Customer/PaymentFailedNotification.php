<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Payment;
use App\Notifications\CustomerDatabaseChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A gateway attempt failed. In-app only: telling a customer "failed" by SMS and
 * then "received" a minute later is noise, and the retry is one tap away.
 */
final class PaymentFailedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Payment $payment)
    {
        $this->onQueue('notifications');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [CustomerDatabaseChannel::class];
    }

    /**
     * @return array{type: string, title: string, message: string, resource_type: string, resource_id: int}
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type'          => $this->notificationType()->value,
            'title'         => (string) __('messages.notifications.payment_failed.title'),
            'message'       => (string) __('messages.notifications.payment_failed.message'),
            'resource_type' => 'payment',
            'resource_id'   => (int) $this->payment->id,
        ];
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::PAYMENT_FAILED;
    }

    public function resourceType(): string
    {
        return 'payment';
    }

    public function resourceId(): int|string|null
    {
        return $this->payment->id;
    }

    public function dedupeScope(string $channel): string
    {
        return "payment_failed:payment:{$this->payment->id}:{$channel}";
    }
}
