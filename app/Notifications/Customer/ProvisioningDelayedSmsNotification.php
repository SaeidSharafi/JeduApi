<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Order;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ProvisioningDelayedSmsNotification extends Notification implements CustomerNotificationContract, ShouldQueue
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
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        $course = $this->courseNames();

        return (new SmsMessage)
            ->content((string) __('messages.notifications.provisioning_delayed.sms', [
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
            ]))
            ->parameters([
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
            ])
            ->type(CustomerNotificationTypeEnum::PROVISIONING_DELAYED->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::PROVISIONING_DELAYED;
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
        return "provisioning_delayed:order:{$this->order->id}:{$channel}";
    }

    private function courseNames(): string
    {
        return $this->order
            ->loadMissing('enrollments.productDeliveryOption.product')
            ->enrollments
            ->map(fn ($enrollment): ?string => $enrollment->productDeliveryOption?->product?->name)
            ->filter()
            ->unique()
            ->implode('، ');
    }
}
