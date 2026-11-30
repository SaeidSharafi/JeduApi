<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notification\CustomerNotificationTypeEnum;

/**
 * A notification the dedupe ledger understands.
 *
 * Implementations expose a stable scope key per channel, so a retried job or a
 * replayed webhook can never deliver the same notification twice on the same
 * channel.
 */
interface CustomerNotificationContract
{
    public function notificationType(): CustomerNotificationTypeEnum;

    public function resourceType(): string;

    public function resourceId(): int|string|null;

    /**
     * The ledger key for one channel, for example `payment_received:payment:12:sms`.
     */
    public function dedupeScope(string $channel): string;
}
