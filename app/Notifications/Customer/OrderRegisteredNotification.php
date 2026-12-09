<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Order;
use App\Models\Payment;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The order exists and nothing is due: an SMS for a free order.
 *
 * `payment_received` stays reserved for a captured online payment, so its "we
 * received your payment" wording never reaches a customer who paid nothing.
 * In-app the order is already covered by `order_placed`; this type exists for
 * the SMS only.
 */
final class OrderRegisteredNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Payment $payment,
        public readonly Order $order,
    ) {
        $this->onQueue('notifications');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return (new SmsMessage)
            ->content((string) __('messages.notifications.order_registered.sms', [
                'order_id' => $this->order->increment_id,
            ]))
            ->parameters([
                'name'     => (string) $notifiable->full_name,
                'order_id' => $this->order->increment_id,
            ])
            ->type(CustomerNotificationTypeEnum::ORDER_REGISTERED->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::ORDER_REGISTERED;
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
        return "order_registered:order:{$this->order->id}:{$channel}";
    }
}
