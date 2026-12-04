<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Enrollment;
use App\Notifications\CustomerDatabaseChannel;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class AccessExpiringNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Enrollment $enrollment,
        public readonly int $days,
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
        return [
            'type'    => $this->notificationType()->value,
            'title'   => (string) __('messages.notifications.access_expiring.title'),
            'message' => (string) __('messages.notifications.access_expiring.message', [
                'days'     => $this->days,
                'order_id' => $this->enrollment->order_id,
            ]),
            'resource_type' => 'enrollment',
            'resource_id'   => (int) $this->enrollment->id,
        ];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        $course = $this->courseName();

        return (new SmsMessage)
            ->content((string) __('messages.notifications.access_expiring.sms', [
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
                'days'   => $this->days,
            ]))
            ->parameters([
                'name'   => (string) $notifiable->full_name,
                'course' => $course,
                'days'   => $this->days,
            ])
            ->type(CustomerNotificationTypeEnum::ACCESS_EXPIRING->smsOption()->logType());
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::ACCESS_EXPIRING;
    }

    public function resourceType(): string
    {
        return 'enrollment';
    }

    public function resourceId(): int|string|null
    {
        return $this->enrollment->id;
    }

    public function dedupeScope(string $channel): string
    {
        $date = $this->enrollment->access_end_date?->toDateString() ?? 'none';

        return "access_expiring:enrollment:{$this->enrollment->id}:{$date}:d{$this->days}:{$channel}";
    }

    private function courseName(): string
    {
        return (string) ($this->enrollment
            ->loadMissing('productDeliveryOption.product')
            ->productDeliveryOption?->product?->name ?? '');
    }
}
