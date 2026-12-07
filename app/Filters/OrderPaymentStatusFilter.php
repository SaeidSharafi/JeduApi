<?php

declare(strict_types=1);

namespace App\Filters;

use App\Enums\Order\OrderPaymentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Filters orders by the payment status they compute, not by a stored column.
 *
 * There is no `orders.payment_status` column: `Order::paymentStatus()` derives it
 * from the order lifecycle, the money received through completed payments and the
 * refunds recorded on the order. This filter translates that ladder into a single
 * SQL condition map so the list can be filtered in the database.
 *
 * A closed order (`OrderStatusEnum::closesPaymentAttempts()`) never reports
 * `pending`: a `cancelled`/`failed` order without money reports `cancelled` and a
 * `completed` order without money reports `paid`. Refund status follows refund
 * completeness only: `refunded` is the order whose every commercial line was
 * refunded (`orders.status = refunded`, so a retained deduction does not leave
 * it `partially_refunded` forever) and `partially_refunded` is any other order
 * with a refunded line or refunded money. The amount facts live on the payload
 * (`total_refunded`, `total_deduction`, `unrefunded_amount`).
 *
 * @implements Filter<Order>
 */
final class OrderPaymentStatusFilter implements Filter
{
    /**
     * {@inheritDoc}
     */
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $status = is_string($value) ? OrderPaymentStatusEnum::tryFrom($value) : null;

        if ($status === null) {
            // An unknown value is a filter mismatch, not a server error.
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereRaw(self::conditionFor($status));
    }

    /**
     * The complete condition map for every computed payment status.
     *
     * The branches are mutually exclusive and follow the same ladder as
     * `Order::paymentStatus()`: refund money wins, then the closed-order
     * mapping, then the paid / partially-paid / pending ladder.
     */
    private static function conditionFor(OrderPaymentStatusEnum $status): string
    {
        $received                = self::receivedAmountSql();
        $refunded                = 'orders.total_refunded';
        $refundedStatus          = self::quoted(OrderStatusEnum::REFUNDED->value);
        $partiallyRefundedStatus = self::quoted(OrderStatusEnum::PARTIALLY_REFUNDED->value);
        $completedStatus         = self::quoted(OrderStatusEnum::COMPLETED->value);
        $cancelledStatuses       = self::quoted(OrderStatusEnum::CANCELLED->value).', '.self::quoted(OrderStatusEnum::FAILED->value);

        $fullRefund = "(orders.status = {$refundedStatus})";
        $anyRefund  = "(({$refunded} > 0) or (orders.status = {$partiallyRefundedStatus}))";

        $noRefund = "(({$refunded} = 0) and (orders.status not in ({$refundedStatus}, {$partiallyRefundedStatus})))";

        $closed          = self::closedStatusesSql();
        $unsettledClosed = "((orders.status in ({$closed})) and ({$received} <= 0))";

        return match ($status) {
            OrderPaymentStatusEnum::REFUNDED           => $fullRefund,
            OrderPaymentStatusEnum::PARTIALLY_REFUNDED => "((orders.status <> {$refundedStatus}) and {$anyRefund})",
            OrderPaymentStatusEnum::CANCELLED          => "({$noRefund} and {$unsettledClosed} and (orders.status in ({$cancelledStatuses})))",
            OrderPaymentStatusEnum::PAID               => "({$noRefund} and (({$unsettledClosed} and (orders.status = {$completedStatus})) or (not {$unsettledClosed} and ((orders.grand_total <= 0) or ({$received} >= orders.grand_total)))))",
            OrderPaymentStatusEnum::PARTIALLY_PAID     => "({$noRefund} and not {$unsettledClosed} and ({$received} > 0) and ({$received} < orders.grand_total))",
            OrderPaymentStatusEnum::PENDING            => "({$noRefund} and not {$unsettledClosed} and ({$received} <= 0) and (orders.grand_total > 0))",
        };
    }

    /**
     * Money actually received: the sum of completed payment attempts.
     */
    private static function receivedAmountSql(): string
    {
        return sprintf(
            '(select coalesce(sum(payments.amount), 0) from payments where payments.order_id = orders.id and payments.status = %s)',
            self::quoted(PaymentStatusEnum::COMPLETED->value),
        );
    }

    /**
     * Every order status that closes payment attempts, taken from the enum so the
     * open/closed definition has a single owner.
     */
    private static function closedStatusesSql(): string
    {
        $closedStatuses = array_filter(
            OrderStatusEnum::cases(),
            fn (OrderStatusEnum $status): bool => $status->closesPaymentAttempts(),
        );

        return implode(', ', array_map(
            fn (OrderStatusEnum $status): string => self::quoted($status->value),
            $closedStatuses,
        ));
    }

    private static function quoted(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
