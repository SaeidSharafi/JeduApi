<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Order;
use App\Notifications\CustomerDatabaseChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The order exists. In-app only: an online payment is confirmed by
 * `payment_received`, and a bank transfer by `order_completed`.
 */
final class OrderPlacedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Order $order)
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
            'title'         => (string) __('messages.notifications.order_placed.title'),
            'message'       => (string) __('messages.notifications.order_placed.message', ['order_id' => $this->order->id]),
            'resource_type' => 'order',
            'resource_id'   => (int) $this->order->id,
        ];
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::ORDER_PLACED;
    }

    public function resourceType(): string
    {
        return 'order';
    }

    public function resourceId(): int|string|null
    {
        return $this->order->id;
    }

    public function dedupeScope(string $channel): string
    {
        return "order_placed:order:{$this->order->id}:{$channel}";
    }
}
