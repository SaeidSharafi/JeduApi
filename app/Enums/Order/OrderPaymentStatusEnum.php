<?php

declare(strict_types=1);

namespace App\Enums\Order;

use App\Traits\AdvanceEnum;

enum OrderPaymentStatusEnum: string
{
    /** @use AdvanceEnum<value-of<self>> */
    use AdvanceEnum;

    case PENDING            = 'pending'; // No payment initiated on an open order
    case PARTIALLY_PAID     = 'partially_paid'; // A payment was made, balance outstanding
    case PAID               = 'paid'; // Paid in full (or a prepayment order settled at its deposit)
    case REFUNDED           = 'refunded';
    case PARTIALLY_REFUNDED = 'partially_refunded';
    case CANCELLED          = 'cancelled'; // Closed order that never received money
}
