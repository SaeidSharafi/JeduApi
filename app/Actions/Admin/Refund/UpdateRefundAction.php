<?php

declare(strict_types=1);

namespace App\Actions\Admin\Refund;

use App\Data\Admin\Refund\RefundUpdateData;
use App\Enums\Order\RefundStatusEnum;
use App\Models\Refund;
use App\Services\MixedOrderRefundCalculator;
use Illuminate\Validation\ValidationException;

final class UpdateRefundAction
{
    public function __construct(
        private readonly MixedOrderRefundCalculator $refundCalculator,
    ) {}

    /**
     * Updates the details of a PENDING refund request.
     * This action is forbidden on refunds that are already processing or completed.
     */
    public function handle(Refund $refund, RefundUpdateData $data): Refund
    {
        // CRITICAL: This action's power is safely limited to the PENDING state.
        if ($refund->status !== RefundStatusEnum::PENDING) {
            throw ValidationException::withMessages([
                'refund' => __('messages.order.refund.only_pending_refunds_can_be_edited'),
            ]);
        }

        $orderItem = $refund->orderItem;

        // Recalculate financial details based on potentially new deduction info.
        // The deduction is taken from the line's catalogue base value and is
        // capped at what the customer actually paid, so editing a deposit
        // refund can never pay out the course price.
        $line = $this->refundCalculator->calculateForLine(
            baseValue: $orderItem->base_price_amount,
            paidValue: $orderItem->paid_amount,
            deductionAmount: $data->deduction_amount,
            deductionPercent: $data->deduction_percent,
        );

        // Update the record with the new, corrected data.
        $refund->update([
            'amount'              => $line['refund_amount'],
            'deduction_amount'    => $line['deduction_amount'],
            'transaction_details' => $data->transaction_details->toArray(),
            'admin_notes'         => $data->admin_notes,
            'note'                => $data->note,
            // We do NOT update the status here. That's a separate action.
        ]);

        return $refund;
    }
}
