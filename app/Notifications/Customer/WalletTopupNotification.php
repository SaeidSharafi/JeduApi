<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Payment;
use App\Notifications\CustomerDatabaseChannel;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class WalletTopupNotification extends Notification implements CustomerNotificationContract, ShouldQueue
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
        return [CustomerDatabaseChannel::class, SmsChannel::class];
    }

    /**
     * @return array{type: string, title: string, message: string, resource_type: string, resource_id: int}
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type'    => $this->notificationType()->value,
            'title'   => (string) __('messages.notifications.wallet_topup.title'),
            'message' => (string) __('messages.notifications.wallet_topup.message', [
                'amount' => number_format((int) $this->payment->amount),
            ]),
            'resource_type' => 'payment',
            'resource_id'   => (int) $this->payment->id,
        ];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return (new SmsMessage)
            ->content((string) __('messages.notifications.wallet_topup.sms', [
                'amount' => number_format((int) $this->payment->amount),
            ]))
            ->parameters([
                'name'   => (string) $notifiable->full_name,
                'amount' => (int) $this->payment->amount,
            ])
            ->type(CustomerNotificationTypeEnum::WALLET_TOPUP->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::WALLET_TOPUP;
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
        return "wallet_topup:payment:{$this->payment->id}:{$channel}";
    }
}
