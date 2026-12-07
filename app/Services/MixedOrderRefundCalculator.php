<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\RefundValidationException;
use Illuminate\Validation\ValidationException;

/**
 * Plans the deduction split for one full-order refund, and the deduction policy
 * for a single Order Item refund.
 *
 * A mixed Order is refunded as commercial units: each standalone Order Item is
 * one unit and each Bundle Purchase is one indivisible unit. A percentage
 * policy is calculated per unit from its snapshotted base value; a fixed policy
 * is first apportioned across units by base-value weight and then distributed
 * within each Bundle by the Bundle refund rules. Every unit caps its effective
 * deduction at the value actually paid, so the effective total can never exceed
 * the refundable paid value and no unit can produce a negative refund.
 */
final class MixedOrderRefundCalculator
{
    public function __construct(
        private readonly BundleRefundDeductionCalculator $componentCalculator,
        private readonly WeightedApportionment $apportionment,
    ) {}

    /**
     * @param  list<array{
     *     base_value: int,
     *     paid_value: int,
     *     components: list<array{order_item_id: int, product_delivery_option_id: int, base_price: int, paid_amount: int}>
     * }>  $units
     * @return array{
     *     policy_deduction_amount: int,
     *     effective_deduction_amount: int,
     *     refund_amount: int,
     *     units: list<array{
     *         policy_deduction_amount: int,
     *         effective_deduction_amount: int,
     *         refund_amount: int,
     *         components: list<array{
     *             order_item_id: int,
     *             product_delivery_option_id: int,
     *             base_price: int,
     *             paid_amount: int,
     *             policy_deduction_amount: int,
     *             effective_deduction_amount: int,
     *             redistributed_amount: int,
     *             refund_amount: int
     *         }>
     *     }>
     * }
     */
    public function calculate(array $units, ?int $deductionAmount, ?int $deductionPercent): array
    {
        $targets = $this->resolvePolicyTargets($units, $deductionAmount, $deductionPercent);

        $calculated = [];
        foreach ($units as $index => $unit) {
            $calculated[] = $this->calculateUnit(
                (int) $unit['paid_value'],
                $unit['components'],
                $targets[$index],
            );
        }

        return [
            'policy_deduction_amount'    => (int) array_sum(array_column($calculated, 'policy_deduction_amount')),
            'effective_deduction_amount' => (int) array_sum(array_column($calculated, 'effective_deduction_amount')),
            'refund_amount'              => (int) array_sum(array_column($calculated, 'refund_amount')),
            'units'                      => $calculated,
        ];
    }

    /**
     * The same policy for one standalone Order Item, used by the single-item
     * refund endpoints.
     *
     * The deduction is a percentage of the line's snapshotted base value — the
     * catalogue price with neither product discount nor deposit — or a fixed
     * amount. Either way it is capped at what the customer actually paid, so
     * the refund is always `paid − deduction` and never negative.
     *
     * A conflicting amount/percent pair is a field-level validation error
     * here, because these endpoints document `deduction_amount` and
     * `deduction_percent` as request fields. The full-order endpoint reports
     * the same conflict as a domain error instead.
     *
     * @return array{deduction_amount: int, refund_amount: int}
     *
     * @throws ValidationException
     */
    public function calculateForLine(
        int $baseValue,
        int $paidValue,
        ?int $deductionAmount,
        ?int $deductionPercent,
    ): array {
        $unit = $this->singleLineUnit($baseValue, $paidValue);

        try {
            $targets = $this->resolvePolicyTargets([$unit], $deductionAmount, $deductionPercent);
        } catch (RefundValidationException $exception) {
            throw ValidationException::withMessages(['deduction_amount' => $exception->getMessage()]);
        }

        $calculated = $this->calculateUnit($unit['paid_value'], $unit['components'], $targets[0]);

        return [
            'deduction_amount' => $calculated['components'][0]['effective_deduction_amount'],
            'refund_amount'    => $calculated['refund_amount'],
        ];
    }

    /**
     * A standalone Order Item as one single-component commercial unit.
     *
     * The component calculator echoes the component ids back but never uses
     * them, so the line endpoints pass zero: they have no component identity
     * to snapshot. Building the unit here keeps those sentinels out of the
     * endpoint-facing method.
     *
     * @return array{
     *     base_value: int,
     *     paid_value: int,
     *     components: list<array{order_item_id: int, product_delivery_option_id: int, base_price: int, paid_amount: int}>
     * }
     */
    private function singleLineUnit(int $baseValue, int $paidValue): array
    {
        $baseValue = max(0, $baseValue);
        $paidValue = max(0, $paidValue);

        return [
            'base_value' => $baseValue,
            'paid_value' => $paidValue,
            'components' => [[
                'order_item_id'              => 0,
                'product_delivery_option_id' => 0,
                'base_price'                 => $baseValue,
                'paid_amount'                => $paidValue,
            ]],
        ];
    }

    /**
     * The one place a unit's deduction split is calculated, shared by the
     * full-order and single-line paths so they cannot drift.
     *
     * @param  list<array{order_item_id: int, product_delivery_option_id: int, base_price: int, paid_amount: int}>  $components
     * @return array{
     *     policy_deduction_amount: int,
     *     effective_deduction_amount: int,
     *     refund_amount: int,
     *     components: list<array{
     *         order_item_id: int,
     *         product_delivery_option_id: int,
     *         base_price: int,
     *         paid_amount: int,
     *         policy_deduction_amount: int,
     *         effective_deduction_amount: int,
     *         redistributed_amount: int,
     *         refund_amount: int
     *     }>
     * }
     */
    private function calculateUnit(int $paidValue, array $components, int $policyDeductionAmount): array
    {
        return $this->componentCalculator->calculate(
            max(0, $paidValue),
            $components,
            $policyDeductionAmount,
        );
    }

    /**
     * @param  list<array{base_value: int, paid_value: int, components: list<array<string, int>>}>  $units
     * @return list<int>
     */
    private function resolvePolicyTargets(array $units, ?int $deductionAmount, ?int $deductionPercent): array
    {
        $baseValues = array_map(
            fn (array $unit): int => max(0, (int) $unit['base_value']),
            $units,
        );

        if ($deductionPercent !== null) {
            $targets = array_map(
                fn (int $baseValue): int => (int) floor(($baseValue * $deductionPercent) / 100),
                $baseValues,
            );

            if ($deductionAmount !== null && array_sum($targets) !== $deductionAmount) {
                throw new RefundValidationException(__('messages.order.refund.deduction_conflict'));
            }

            return $targets;
        }

        return $this->apportionment->distribute(max(0, $deductionAmount ?? 0), $baseValues);
    }
}
