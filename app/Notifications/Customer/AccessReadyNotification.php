<?php

declare(strict_types=1);

namespace App\Notifications\Customer;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Models\Enrollment;
use App\Notifications\CustomerDatabaseChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Access for one enrollment is ready.
 *
 * The SMS is sent by `NotifyAccessReadyJob`, coalesced per order, so a
 * three-course order produces three in-app rows but one text.
 */
final class AccessReadyNotification extends Notification implements CustomerNotificationContract, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Enrollment $enrollment)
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
            'title'         => (string) __('messages.notifications.access_ready.title'),
            'message'       => (string) __('messages.notifications.access_ready.message', [
                'order_id' => $this->enrollment->order_id,
            ]),
            'resource_type' => 'enrollment',
            'resource_id'   => (int) $this->enrollment->id,
        ];
    }

    public function notificationType(): CustomerNotificationTypeEnum
    {
        return CustomerNotificationTypeEnum::ACCESS_READY;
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
        return "access_ready:enrollment:{$this->enrollment->id}:{$channel}";
    }
}
