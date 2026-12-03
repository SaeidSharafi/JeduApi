<?php

declare(strict_types=1);

namespace App\Enums\Product;

enum DeliveryOptionUnavailableReasonEnum: string
{
    case FULL        = 'full';
    case ENDED       = 'ended';
    case NOT_STARTED = 'not_started';
}
