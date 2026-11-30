<?php

declare(strict_types=1);

namespace App\Enums\Sms;

/**
 * How quickly a notification option promises to reach the customer.
 *
 * This is a business property of the option, not of the provider: an `instant`
 * option must leave the provider immediately (pattern or service-line text),
 * while a `bulk` option tolerates the provider's queued text path.
 */
enum SmsDeliveryEnum: string
{
    case INSTANT = 'instant';
    case BULK    = 'bulk';

    public function label(): string
    {
        return __("sms.delivery.{$this->value}");
    }
}
