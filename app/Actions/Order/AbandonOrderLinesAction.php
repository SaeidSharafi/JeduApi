<?php

declare(strict_types=1);

namespace App\Actions\Order;

use App\Enums\Order\OrderItemStatusEnum;
use App\Models\Order;
use App\Services\ProductReservationService;

/**
 * Abandons the still-pending lines of an order that will not be fulfilled.
 *
 * Every pending line holds a seat, so the seat is released. When the order never
 * collected its bill the line is also closed: a closed order carrying a
 * `pending` line keeps the customer screen and the refund guard in a state that
 * cannot happen. A settled bill keeps its pending lines open — under manual
 * approval a paid deposit is still `pending`, and closing it would put the line
 * out of reach of the refund actions.
 *
 * This is the single owner of that rule: cancellation, an admin flip to
 * `failed` and an order created directly as `cancelled`/`failed` all call it.
 */
final readonly class AbandonOrderLinesAction
{
    public function __construct(
        private ProductReservationService $productReservationService,
    ) {}

    public function handle(Order $order): void
    {
        $order->loadMissing('items');

        $billWasCollected = $order->grand_total > 0
            && $order->total_paid >= $order->grand_total;

        foreach ($order->items as $item) {
            // A completed line consumed its reservation when payment landed, and
            // releasing it again would hand the same seat to another order.
            if ($item->status !== OrderItemStatusEnum::PENDING) {
                continue;
            }

            $this->productReservationService->release($item->product_delivery_option_id, $item->qty_ordered);

            if ($billWasCollected) {
                continue;
            }

            $item->status = OrderItemStatusEnum::CANCELLED;
            $item->saveQuietly();
        }
    }
}
