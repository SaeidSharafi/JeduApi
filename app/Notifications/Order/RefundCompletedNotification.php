<?php

declare(strict_types=1);

namespace App\Notifications\Order;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Refund;
use App\Notifications\CustomerDatabaseChannel;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class RefundCompletedNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Refund $refund,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [CustomerDatabaseChannel::class, 'mail', SmsChannel::class];
    }

    /**
     * @return array{type: string, title: string, message: string, resource_type: string, resource_id: int}
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type'    => $this->notificationType()->value,
            'title'   => (string) __('messages.notifications.refund_completed.title'),
            'message' => (string) __('messages.notifications.refund_completed.message', [
                'order_id' => $this->refund->order_id,
                'amount'   => number_format((int) $this->refund->amount),
            ]),
            'resource_type' => 'refund',
            'resource_id'   => (int) $this->refund->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order  = $this->refund->orderItem->order;
        $item   = $this->refund->orderItem;
        $method = $order->payments()->oldest()->value('method')?->value;

        $message = (new MailMessage)
            ->subject("استرداد وجه سفارش #{$order->id}")
            ->line("درخواست استرداد وجه برای سفارش شماره {$order->id} تأیید شد.")
            ->line("آیتم: {$item->name}")
            ->line('مبلغ استرداد: '.number_format($this->refund->amount).' ریال');

        $message = match ($method) {
            'digipay' => $message->line('کد رهگیری: '.($this->refund->transaction_details['gateway_tracking_code'] ?? '—')),
            'wallet'  => $message->line('مبلغ به کیف پول شما اضافه شد.'),
            'bank_transfer',
            'mellat_gateway',
            'acecr_gateway',
            'acecr_legacy_gateway' => $message->line('مبلغ توسط مدیر سیستم به حساب شما واریز خواهد شد.'),
            default                => $message,
        };

        return $message->line('دسترسی شما به این دوره لغو شده است.');
    }

    public function toSms(object $notifiable): SmsMessage
    {
        $orderNumber = $this->refund->orderItem->order->increment_id;
        $amount      = $this->refund->amount;

        $customerName = (string) $notifiable->full_name;

        return (new SmsMessage)
            ->content("«{$customerName}» عزیز، استرداد وجه سفارش #{$orderNumber} به مبلغ ".number_format($amount).' ریال تأیید شد.')
            ->parameters([
                'name'     => $customerName,
                'order_id' => $orderNumber,
                'amount'   => $amount,
            ])
            ->type(CustomerNotificationTypeEnum::REFUND_COMPLETED->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::REFUND_COMPLETED;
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
        return "refund_completed:refund:{$this->refund->id}:{$channel}";
    }
}
