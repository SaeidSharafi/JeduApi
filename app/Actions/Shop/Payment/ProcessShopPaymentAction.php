<?php

declare(strict_types=1);

namespace App\Actions\Shop\Payment;

use App\Actions\Payment\FailPaymentAttemptAction;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionErrorCodeEnum;
use App\Exceptions\ShopPaymentProcessingException;
use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Exceptions\Wallet\WalletNotActive;
use App\Models\Payment;
use App\Services\Payment\PaymentOutcomeClassifier;
use App\Services\Payment\PaymentProcessorFactory;
use Throwable;

final readonly class ProcessShopPaymentAction
{
    public function __construct(
        private PaymentProcessorFactory $processorFactory,
        private FailPaymentAttemptAction $failPaymentAttempt,
        private PaymentOutcomeClassifier $outcomeClassifier,
    ) {}

    public function handle(Payment $payment): PaymentProcessResultData
    {
        try {
            return $this->processorFactory->make($payment->method)->process($payment);
        } catch (Throwable $exception) {
            $failureCode = match (true) {
                $exception instanceof WalletInsufficientBalanceException => PaymentTransactionErrorCodeEnum::INSUFFICIENT_WALLET_BALANCE,
                $exception instanceof WalletNotActive                    => PaymentTransactionErrorCodeEnum::WALLET_NOT_ACTIVE,
                default                                                  => null,
            };

            if ($failureCode !== null) {
                $this->failPaymentAttempt->handle($payment->id, $failureCode);
                $payment = $payment->fresh() ?? $payment;

                if ($payment->status === PaymentStatusEnum::COMPLETED) {
                    return PaymentProcessResultData::completed($payment);
                }
            } else {
                // Persist the ambiguity on the attempt itself. A refreshed order
                // must not offer a retry that could double-charge a payment the
                // gateway may still settle. The flag survives request state.
                $outcome = $this->outcomeClassifier->classify($payment->status, $exception);
                if (in_array($outcome, [PaymentOutcomeClassifier::UNKNOWN, PaymentOutcomeClassifier::PENDING], true)) {
                    $payment->update([
                        'data' => array_merge($payment->data ?? [], [
                            'initiation_outcome' => $outcome,
                        ]),
                    ]);
                }
            }

            throw new ShopPaymentProcessingException($payment->fresh(), $exception);
        }
    }
}
