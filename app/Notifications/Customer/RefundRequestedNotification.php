<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Refund;
use App\Notifications\CustomerDatabaseChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A refund was opened. In-app only: the money movement is still pending, and
 * `refund_completed` carries the outcome.
 */
final class RefundRequestedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Refund $refund)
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
            'title'         => (string) __('messages.notifications.refund_requested.title'),
            'message'       => (string) __('messages.notifications.refund_requested.message', [
                'order_id' => $this->refund->order_id,
                'amount'   => number_format((int) $this->refund->amount),
            ]),
            'resource_type' => 'refund',
            'resource_id'   => (int) $this->refund->id,
        ];
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::REFUND_REQUESTED;
    }

    public function resourceType(): string
    {
        return 'refund';
    }

    public function resourceId(): int|string|null
    {
        return $this->refund->id;
    }

    public function dedupeScope(string $channel): string
    {
        return "refund_requested:refund:{$this->refund->id}:{$channel}";
    }
}
