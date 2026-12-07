<?php

declare(strict_types=1);

namespace App\Exceptions\Gateway;

/**
 * A provider explicitly rejected the payment request before any charge existed.
 *
 * Unlike a transport or upstream failure, this is a definitive decline: the
 * attempt can be closed as FAILED without risking a double charge.
 */
final class PaymentGatewayRejectedException extends BankException
{
    public function errorCode(): string
    {
        return 'GATEWAY_REJECTED';
    }
}
