<?php

declare(strict_types=1);

namespace App\Observers;

use App\Events\RefundRequestedEvent;
use App\Models\Refund;

/**
 * Announces every refund the moment it is opened.
 *
 * A refund is created in three places (CreateRefundAction, RefundOrderAction,
 * RefundBundlePurchaseAction); observing the model keeps the notification
 * correct without duplicating the dispatch at each call site.
 */
final class RefundObserver
{
    public function created(Refund $refund): void
    {
        RefundRequestedEvent::dispatch($refund);
    }
}
