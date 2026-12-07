<?php

declare(strict_types=1);

namespace App\Data\Admin\Refund;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * What refunding the whole order would pay right now, line by line.
 *
 * The admin submits a deduction (a flat amount or a percentage of the
 * catalogue value) and reads the resulting `deduction_amount` and
 * `refund_amount` per unit before creating anything.
 */
final class RefundPreviewData extends Data
{
    /**
     * @param  Collection<int, RefundPreviewUnitData>  $units
     */
    public function __construct(
        public readonly int $order_id,
        public readonly int $base_value,
        public readonly int $paid_value,
        public readonly int $deduction_amount,
        public readonly int $refund_amount,
        #[DataCollectionOf(RefundPreviewUnitData::class)]
        public readonly Collection $units,
    ) {}
}
