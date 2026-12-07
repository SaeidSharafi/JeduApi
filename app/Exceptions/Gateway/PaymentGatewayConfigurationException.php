<?php

declare(strict_types=1);

namespace App\Exceptions\Gateway;

/**
 * The gateway cannot be used because a required local credential or endpoint is
 * missing. Nothing was sent to the provider, so the attempt is a definitive
 * local failure and the customer may choose another payment method.
 */
final class PaymentGatewayConfigurationException extends BankException
{
    public function errorCode(): string
    {
        return 'GATEWAY_NOT_CONFIGURED';
    }
}
