<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Enums\Order\OrderPaymentStatusEnum;
use App\Models\Order;
use App\Models\Payment;
use App\Notifications\CustomerDatabaseChannel;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * An online payment landed on an order.
 *
 * One notification covers the full and the partial case: the in-app message
 * reports the remaining balance, while the SMS stays a neutral "payment
 * received" because a pattern is fixed text with at most two variables.
 */
final class PaymentReceivedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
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
        return [CustomerDatabaseChannel::class, SmsChannel::class];
    }

    /**
     * @return array{type: string, title: string, message: string, resource_type: string, resource_id: int}
     */
    public function toDatabase(object $notifiable): array
    {
        $partiallyPaid = $this->order->payment_status === OrderPaymentStatusEnum::PARTIALLY_PAID->value;

        return [
            'type'    => $this->notificationType()->value,
            'title'   => (string) __('messages.notifications.payment_received.title'),
            'message' => $partiallyPaid
                ? (string) __('messages.notifications.payment_received.message_partial', [
                    'order_id'  => $this->order->id,
                    'amount'    => number_format((int) $this->payment->amount),
                    'remaining' => number_format(max(0, (int) $this->order->balance_due)),
                ])
                : (string) __('messages.notifications.payment_received.message', [
                    'order_id' => $this->order->id,
                    'amount'   => number_format((int) $this->payment->amount),
                ]),
            'resource_type' => 'order',
            'resource_id'   => (int) $this->order->id,
        ];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return (new SmsMessage)
            ->content((string) __('messages.notifications.payment_received.sms', [
                'order_id' => $this->order->increment_id,
                'amount'   => number_format((int) $this->payment->amount),
            ]))
            ->parameters([
                'name'     => (string) $notifiable->full_name,
                'order_id' => $this->order->increment_id,
                'amount'   => (int) $this->payment->amount,
            ])
            ->type(CustomerNotificationTypeEnum::PAYMENT_RECEIVED->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::PAYMENT_RECEIVED;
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
        return "payment_received:payment:{$this->payment->id}:{$channel}";
    }
}
