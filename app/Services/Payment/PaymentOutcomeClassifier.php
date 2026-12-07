<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\PaymentExceptionContract;
use App\Enums\Payment\PaymentStatusEnum;
use App\Exceptions\Gateway\DigipayException;
use App\Exceptions\Gateway\MellatException;
use App\Exceptions\Wallet\WalletNotActive;
use App\Services\Payment\Digipay\DigipayPaymentStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use SoapFault;
use Throwable;

/**
 * Single source of truth for the customer-visible outcome of a payment attempt.
 *
 * Both the API envelope and the gateway processors classify a failure here, so
 * a transport/ambiguous failure can never be persisted as a confirmed decline
 * while the response tells the customer the outcome is unknown.
 */
final class PaymentOutcomeClassifier
{
    public const string SUCCESSFUL = 'successful';

    public const string PENDING = 'pending';

    public const string FAILED = 'failed';

    public const string UNKNOWN = 'unknown';

    public function classify(?PaymentStatusEnum $paymentStatus, ?Throwable $exception): string
    {
        if ($paymentStatus === PaymentStatusEnum::COMPLETED) {
            return self::SUCCESSFUL;
        }

        if ($exception !== null) {
            return $this->classifyException($exception);
        }

        return $paymentStatus === PaymentStatusEnum::FAILED ? self::FAILED : self::PENDING;
    }

    public function classifyException(Throwable $exception): string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectionException || $cause instanceof SoapFault) {
                return self::UNKNOWN;
            }
        }

        if ($exception instanceof MellatException) {
            return $exception->errorId <= 0 ? self::UNKNOWN : self::FAILED;
        }

        if ($exception instanceof DigipayException) {
            $code = $exception->getDigipayCode();

            if ($code <= 0
                || $code === 408
                || ($code >= 500 && $code <= 599)
                || in_array($code, [DigipayPaymentStatus::VERIFY_TIMEOUT, DigipayPaymentStatus::VERIFY_INDETERMINATE], true)) {
                return self::UNKNOWN;
            }

            return $code === DigipayPaymentStatus::IN_PROGRESS ? self::PENDING : self::FAILED;
        }

        return $exception instanceof WalletNotActive
            || $exception instanceof PaymentExceptionContract
            || $exception instanceof ValidationException
            ? self::FAILED
            : self::UNKNOWN;
    }

    /**
     * Whether a processor may persist the attempt as definitely FAILED.
     *
     * Ambiguous/pending outcomes must stay PENDING so a refreshed order cannot
     * offer a blind retry for a payment that may still be settling.
     */
    public function isDefinitiveFailure(?PaymentStatusEnum $paymentStatus, ?Throwable $exception): bool
    {
        return $this->classify($paymentStatus, $exception) === self::FAILED;
    }
}
