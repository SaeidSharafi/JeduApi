<?php

declare(strict_types=1);

namespace App\Actions\Notification;

use App\Contracts\Notifications\CustomerNotificationContract;
use App\Models\NotificationDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Claims and settles one notification delivery per channel.
 *
 * A claim is taken before the send and released only by a terminal status, so
 * queue retries resend only the channels that did not succeed and a replayed
 * event cannot deliver twice. A `pending` row older than two minutes is treated
 * as abandoned and may be re-claimed by a retry.
 */
final class SendCustomerNotificationAction
{
    public function claim(User $user, CustomerNotificationContract $notification, string $channel): ?NotificationDelivery
    {
        $key = $notification->dedupeScope($channel);
        $now = now();

        $inserted = NotificationDelivery::query()->insertOrIgnore([
            'user_id'       => $user->id,
            'type'          => $notification->notificationType()->value,
            'resource_type' => $notification->resourceType(),
            'resource_id'   => $notification->resourceId() !== null ? (string) $notification->resourceId() : null,
            'channel'       => $channel,
            'dedupe_key'    => $key,
            'status'        => NotificationDelivery::STATUS_PENDING,
            'attempts'      => 1,
            'claimed_at'    => $now,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        $delivery = NotificationDelivery::query()->where('dedupe_key', $key)->first();

        if ($inserted === 1) {
            return $delivery;
        }

        if (! $delivery instanceof NotificationDelivery || $delivery->isTerminal()) {
            return null;
        }

        $stale = $delivery->claimed_at === null
            || $delivery->claimed_at->lte($now->copy()->subSeconds(NotificationDelivery::STALE_AFTER_SECONDS));

        if (! $stale) {
            return null;
        }

        $updated = NotificationDelivery::query()
            ->whereKey($delivery->id)
            ->where('status', $delivery->status)
            ->update([
                'status'     => NotificationDelivery::STATUS_PENDING,
                'attempts'   => DB::raw('attempts + 1'),
                'claimed_at' => $now,
                'updated_at' => $now,
            ]);

        return $updated === 1 ? $delivery->fresh() : null;
    }

    public function markSent(NotificationDelivery $delivery): void
    {
        $this->settle($delivery, NotificationDelivery::STATUS_SENT);
    }

    public function markSkipped(NotificationDelivery $delivery, ?string $reason = null): void
    {
        $this->settle($delivery, NotificationDelivery::STATUS_SKIPPED, $reason);
    }

    public function markFailed(NotificationDelivery $delivery, string $error): void
    {
        $this->settle($delivery, NotificationDelivery::STATUS_FAILED, $error);
    }

    private function settle(NotificationDelivery $delivery, string $status, ?string $error = null): void
    {
        $delivery->forceFill([
            'status'       => $status,
            'last_error'   => $error,
            'completed_at' => now(),
        ])->save();
    }
}
