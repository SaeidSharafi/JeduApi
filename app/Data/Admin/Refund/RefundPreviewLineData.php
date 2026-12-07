<?php

declare(strict_types=1);

namespace App\Data\Admin\Refund;

use Spatie\LaravelData\Data;

/**
 * The money a single order line contributes to a refund preview.
 */
final class RefundPreviewLineData extends Data
{
    public function __construct(
        public readonly int $order_item_id,
        public readonly string $name,
        public readonly int $base_value,
        public readonly int $paid_value,
        public readonly int $deduction_amount,
        public readonly int $refund_amount,
    ) {}
}
