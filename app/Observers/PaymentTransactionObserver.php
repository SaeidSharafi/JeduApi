<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\Payment\PaymentTransactionErrorCodeEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Events\PaymentFailedEvent;
use App\Models\PaymentTransaction;

/**
 * Announces a gateway failure, but not the failures that are really order
 * housekeeping.
 *
 * `FailPaymentAttemptAction` closes attempts with a query-builder update, which
 * fires no model events; those rows carry ORDER_CLOSED / STUCK_TIMEOUT and are
 * skipped here anyway. Gateway processors update the transaction model, so the
 * customer-facing failures this observer cares about are all covered.
 */
final class PaymentTransactionObserver
{
    public function saved(PaymentTransaction $transaction): void
    {
        if (! $transaction->wasRecentlyCreated && ! $transaction->wasChanged('status')) {
            return;
        }

        if ($transaction->status !== PaymentTransactionStatusEnum::FAILED) {
            return;
        }

        if (in_array($transaction->error_code, [
            PaymentTransactionErrorCodeEnum::ORDER_CLOSED->value,
            PaymentTransactionErrorCodeEnum::STUCK_TIMEOUT->value,
        ], true)) {
            return;
        }

        $payment = $transaction->payment()->first();

        if ($payment === null) {
            return;
        }

        PaymentFailedEvent::dispatch($payment);
    }
}
