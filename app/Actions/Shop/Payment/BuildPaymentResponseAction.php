<?php

declare(strict_types=1);

namespace App\Actions\Shop\Payment;

use App\Contracts\Payment\PaymentExceptionContract;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Data\Shop\Cart\CheckoutResponseData;
use App\Data\Shop\Payment\PaymentInitiationResponseData;
use App\Data\Shop\Payment\PaymentResponseData;
use App\Data\Shop\Payment\PaymentSummaryData;
use App\Data\Shop\Student\Order\OrderData;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Exceptions\Gateway\DigipayException;
use App\Exceptions\Gateway\MellatException;
use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Exceptions\Wallet\WalletNotActive;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payment\Digipay\DigipayPaymentStatus;
use App\Services\Payment\PaymentOutcomeClassifier;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

final class BuildPaymentResponseAction
{
    private const array MELLAT_CALLBACK_ERROR_CODE_ALLOWLIST = ['12', '17'];

    public function __construct(private PaymentOutcomeClassifier $outcomeClassifier) {}

    public function checkoutResponse(PaymentProcessResultData $result): CheckoutResponseData
    {
        $order = $result->payment->order?->fresh(['payments.transactions'])
            ?? throw new LogicException('Checkout payment must belong to an order.');

        return new CheckoutResponseData(
            order: OrderData::fromModel($order),
            redirect_url: $result->redirect_url,
            redirect_data: $result->redirect_data,
            redirect_method: $result->redirect_method,
            requires_redirect: $result->requiresRedirect(),
        );
    }

    public function initiationResponse(PaymentProcessResultData $result): PaymentInitiationResponseData
    {
        $payment = $result->payment;

        return new PaymentInitiationResponseData(
            payment: new PaymentSummaryData(
                id: $payment->id,
                uuid: $payment->uuid,
                amount: $payment->amount,
                method: $payment->method?->value,
                status: $payment->status?->value,
                purpose: $payment->purpose?->value,
                last_gateway_reference: $payment->last_gateway_reference,
                attempt_count: $payment->attempt_count ?? 0,
            ),
            requires_redirect: $result->requiresRedirect(),
            redirect_url: $result->redirect_url,
            redirect_data: $result->redirect_data,
            redirect_method: $result->redirect_method,
        );
    }

    public function initiationMessage(PaymentProcessResultData $result): string
    {
        return $this->message($this->handle(payment: $result->payment), requiresRedirect: $result->requiresRedirect());
    }

    public function handle(
        ?Payment $payment = null,
        ?Throwable $exception = null,
        ?Order $order = null,
    ): PaymentResponseData {
        $order ??= $payment?->order;
        $order           = $order?->fresh();
        $status          = $this->outcomeClassifier->classify($payment?->status, $exception);
        $mellatErrorCode = $status === 'failed' && $exception === null
            ? $this->mellatCallbackErrorCode($payment)
            : null;
        $errorCode = match (true) {
            $status === 'successful'                          => null,
            $exception instanceof WalletNotActive             => 'WALLET_NOT_ACTIVE',
            $exception instanceof PaymentExceptionContract    => $exception->errorCode(),
            $exception instanceof ValidationException         => 'PAYMENT_VALIDATION_FAILED',
            $exception                               !== null => 'UNKNOWN_ERROR',
            $status === 'failed' && $mellatErrorCode !== null => 'MELLAT_ERROR_'.$mellatErrorCode,
            $status === 'failed'                              => 'PAYMENT_FAILED',
            default                                           => null,
        };

        return new PaymentResponseData(
            status: $status,
            order_id: $order?->increment_id,
            payment_id: $payment?->uuid,
            error_code: $errorCode,
            can_retry: $status       === 'failed'
                && $payment?->status === PaymentStatusEnum::FAILED
                && $order?->status   === OrderStatusEnum::PENDING
                && $order->balance_due > 0,
        );
    }

    public function message(PaymentResponseData $data, ?Throwable $exception = null, bool $requiresRedirect = false): string
    {
        return match ($data->status) {
            'successful' => __('messages.payment.completed_successfully'),
            'pending'    => $requiresRedirect
                ? __('messages.payment.initiated')
                : __('messages.wallet.payment_pending_verification'),
            'failed' => match (true) {
                $exception instanceof WalletNotActive                    => $exception->getMessage(),
                $exception instanceof WalletInsufficientBalanceException => $exception->userMessage(),
                $exception instanceof DigipayException                   => DigipayPaymentStatus::getMessage($exception->getDigipayCode()),
                $exception instanceof MellatException                    => $exception->userMessage(),
                default                                                  => __('messages.action_failed'),
            },
            default => __('messages.server_error'),
        };
    }

    private function mellatCallbackErrorCode(?Payment $payment): ?string
    {
        if ($payment?->method !== PaymentMethodEnum::MELLAT_GATEWAY || $payment->status !== PaymentStatusEnum::FAILED) {
            return null;
        }

        $transaction = $payment->latestTransaction;
        $errorCode   = $transaction?->error_code;

        if ($transaction?->status !== PaymentTransactionStatusEnum::FAILED
            || ! is_string($errorCode)
            || ! in_array($errorCode, self::MELLAT_CALLBACK_ERROR_CODE_ALLOWLIST, true)) {
            return null;
        }

        return $errorCode;
    }
}
