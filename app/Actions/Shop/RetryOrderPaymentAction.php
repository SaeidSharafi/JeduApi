<?php

declare(strict_types=1);

namespace App\Actions\Shop;

use App\Actions\Payment\PreparePendingPaymentAction;
use App\Actions\Shop\Payment\ProcessShopPaymentAction;
use App\Actions\Wallet\AssertSufficientWalletBalanceAction;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentPurposeEnum;
use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RetryOrderPaymentAction
{
    public function __construct(
        private ProcessShopPaymentAction $processShopPayment,
        private AssertSufficientWalletBalanceAction $assertWalletBalance,
    ) {}

    /**
     * Retry payment for a failed/pending order.
     *
     * This allows customers to attempt payment again on orders that:
     * - Are in PENDING status
     * - Have failed or pending payment attempts
     * - Still have outstanding balance
     *
     * NOTE: The amount billed is the order's outstanding balance
     * (`balance_due` = billable total − completed payments). A prepayment
     * (deposit) order is billed only its deposit; the rest of the course value
     * lives in `prepayment_remainder` and is settled outside the e-shop, so it
     * is never charged online here. Callers should omit $amountToPay — the HTTP
     * retry endpoint accepts no client-supplied amount.
     *
     * @param  Order  $order  The order to retry payment for
     * @param  PaymentMethodEnum  $paymentMethod  The payment method to use for retry
     * @param  int|null  $amountToPay  Optional: Amount to pay (defaults to balance_due)
     * @param  Authenticatable|null  $actor  Customer initiating the retry (defaults to the order customer)
     * @return PaymentProcessResultData Result of payment processing (may include redirect)
     *
     * @throws ValidationException If order cannot be retried
     * @throws WalletInsufficientBalanceException If a wallet retry cannot fund the amount
     */
    public function handle(
        Order $order,
        PaymentMethodEnum $paymentMethod,
        ?int $amountToPay = null,
        ?Authenticatable $actor = null,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): PaymentProcessResultData {
        if ($paymentMethod === PaymentMethodEnum::SIMULATOR
            && (! app()->environment('e2e') || ! config('payments.simulator.enabled'))) {
            throw ValidationException::withMessages([
                'payment_method' => __('messages.payment_method_unavailable'),
            ]);
        }

        $payment = DB::transaction(function () use ($order, $paymentMethod, $amountToPay, $actor, $ipAddress, $userAgent): Payment {
            // Lock the order so the abandonment sweeper cannot cancel it between
            // the eligibility check and payment creation. Whichever transaction
            // wins, the loser re-reads the committed state: a cancelled order
            // rejects the retry, and a fresh payment attempt blocks cancellation.
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $this->validateOrderEligibility($order);

            $amountToPay = $amountToPay ?? $order->balance_due;

            if ($amountToPay <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.custom.checkout.no_outstanding_balance'),
                ]);
            }

            if ($amountToPay > $order->balance_due) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.custom.checkout.payment_exceeds_balance_due', ['balance_due' => $order->balance_due]),
                ]);
            }

            // Reject an unfunded wallet retry before it creates another
            // PENDING payment attempt. The processor's locked debit remains
            // authoritative for a balance change racing this pre-flight.
            if ($paymentMethod === PaymentMethodEnum::WALLET) {
                $this->assertWalletBalance->execute($order->customer, $amountToPay);
            }

            return app(PreparePendingPaymentAction::class)->handle(
                actor: $actor ?? $order->customer,
                customerId: $order->customer_id,
                method: $paymentMethod,
                purpose: PaymentPurposeEnum::ORDER,
                amount: $amountToPay,
                order: $order,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );
        });

        return $this->processShopPayment->handle($payment);
    }

    /**
     * Validate that the order is eligible for payment retry.
     *
     * @throws ValidationException
     */
    private function validateOrderEligibility(Order $order): void
    {
        // Order must be in PENDING status
        if ($order->status !== OrderStatusEnum::PENDING) {
            throw ValidationException::withMessages([
                'order' => __('validation.custom.checkout.order_not_eligible_for_payment_retry', ['order_status' => $order->status->translate()]),
            ]);
        }

        // Order must have outstanding balance
        if ($order->balance_due <= 0) {
            throw ValidationException::withMessages([
                'order' => __('validation.custom.checkout.order_fully_paid'),
            ]);
        }
    }
}
