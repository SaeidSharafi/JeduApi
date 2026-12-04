<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Order;
use App\Notifications\CustomerDatabaseChannel;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The order was confirmed, either automatically after payment or by an admin.
 *
 * This is the only SMS a bank-transfer customer receives: the payment itself
 * sends nothing, and the confirmation arrives when the transfer is verified.
 */
final class OrderCompletedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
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
        return [CustomerDatabaseChannel::class, SmsChannel::class];
    }

    /**
     * @return array{type: string, title: string, message: string, resource_type: string, resource_id: int}
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type'          => $this->notificationType()->value,
            'title'         => (string) __('messages.notifications.order_completed.title'),
            'message'       => (string) __('messages.notifications.order_completed.message', ['order_id' => $this->order->id]),
            'resource_type' => 'order',
            'resource_id'   => (int) $this->order->id,
        ];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        $course = $this->courseName();

        return (new SmsMessage)
            ->content((string) __('messages.notifications.order_completed.sms', [
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
            ]))
            ->parameters([
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
            ])
            ->type(CustomerNotificationTypeEnum::ORDER_COMPLETED->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::ORDER_COMPLETED;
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
        return "order_completed:order:{$this->order->id}:{$channel}";
    }

    /**
     * The product short name shown in the confirmation pattern.
     *
     * One SMS covers the whole order, so a multi-item order uses its first
     * item; the pattern carries one course placeholder only.
     */
    private function courseName(): string
    {
        $item = $this->order
            ->loadMissing('items.productDeliveryOption.product')
            ->items
            ->first();

        $product = $item?->productDeliveryOption?->product;

        return (string) ($product?->short_name
            ?: $product?->productable?->short_name
            ?: $item?->name
            ?: '');
    }
}
