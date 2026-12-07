<?php

declare(strict_types=1);

namespace App\Data\Admin\Refund;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One refundable commercial unit (a standalone line or an indivisible Bundle
 * Purchase) with the deduction the current policy would apply to it.
 */
final class RefundPreviewUnitData extends Data
{
    /**
     * @param  Collection<int, RefundPreviewLineData>  $lines
     */
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $name,
        public readonly int $base_value,
        public readonly int $paid_value,
        public readonly int $deduction_amount,
        public readonly int $refund_amount,
        #[DataCollectionOf(RefundPreviewLineData::class)]
        public readonly Collection $lines,
    ) {}
}
