<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Models\User;
use App\Services\OrderReceiptTotals;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

final class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $customerFactory = User::factory();

        return [
            'increment_id'           => $this->faker->unique()->randomNumber(6),
            'status'                 => $this->faker->randomElement(OrderStatusEnum::getAllValues()),
            'customer_id'            => $customerFactory,
            'customer_email'         => fn (array $attributes) => User::find($attributes['customer_id'])->email,
            'customer_phone'         => fn (array $attributes) => User::find($attributes['customer_id'])->phone,
            'customer_first_name'    => fn (array $attributes) => User::find($attributes['customer_id'])->first_name,
            'customer_last_name'     => fn (array $attributes) => User::find($attributes['customer_id'])->last_name,
            'customer_snapshot_json' => fn (array $attributes) => User::find($attributes['customer_id'])->toArray(),
            'total_item_count'       => 0,
            'total_qty_ordered'      => 0,
            'subtotal'               => 0,
            'discount_amount'        => 0,
            'tax_amount'             => 0,
            'grand_total'            => 0,
            'currency_code'          => $this->faker->currencyCode(),
            'applied_coupon_code'    => $this->faker->word(),
            'admin_notes'            => $this->faker->word(),
            'created_at'             => Carbon::now(),
            'updated_at'             => Carbon::now(),
            'created_by'             => Staff::factory(),
        ];
    }

    public function withCalculatedTotals(array $items): self
    {
        // A calculated order is a live bill by default: a random closed status
        // would make balance_due zero and produce non-deterministic money tests.
        // An explicit create(['status' => ...]) still wins over this state.
        return $this->state(['status' => OrderStatusEnum::PENDING->value])
            ->has(
                OrderItem::factory()
                    ->count(count($items))
                    ->sequence(...$items), // The spread operator provides the sequence
                'items'
            )->afterCreating(fn (Order $order) => $this->recalculateReceiptTotals($order));
    }

    public function withCalculatedTotalsAutomated(): self
    {
        return $this->state(['status' => OrderStatusEnum::PENDING->value])
            ->afterCreating(fn (Order $order) => $this->recalculateReceiptTotals($order));
    }

    /**
     * STATE: Use an existing User instead of creating a new one.
     */
    public function useExistingCustomer(): self
    {
        return $this->state(function (array $attributes) {
            // Find a random existing user, or create one if the DB is empty.
            $customer = User::inRandomOrder()->first() ?? User::factory()->create();

            // Return the state array. This will now prevent the default User::factory() from running.
            return [
                'customer_id'            => $customer->id,
                'customer_email'         => $customer->email,
                'customer_phone'         => $customer->phone,
                'customer_first_name'    => $customer->first_name,
                'customer_last_name'     => $customer->last_name,
                'customer_snapshot_json' => $customer->toArray(),
            ];
        });
    }

    /**
     * HELPER STATE: Attach a given number of OrderItems to the Order.
     */
    public function withItems(int $count = 1): static
    {
        // This is a shortcut for the has() relationship method.
        // It will create $count new OrderItems and associate them with this Order.
        return $this->has(OrderItem::factory()->count($count), 'items');
    }

    /**
     * Recompute the receipt columns from the persisted lines, the same way the
     * receipt contract does. Both calculated states delegate here so they can
     * never disagree with each other:
     *
     * - a deposit (pre-payment) line bills its `total` once — the deposit for
     *   the whole line, never `total × qty_ordered`;
     * - a full-payment line bills `(price − discount_amount + tax_amount) × qty_ordered`.
     *
     * `subtotal` and `prepayment_remainder` come from their single owner,
     * {@see OrderReceiptTotals}.
     */
    private function recalculateReceiptTotals(Order $order): void
    {
        $order->load('items');

        $lines = $order->items->map(fn (OrderItem $item): array => [
            'price'        => (int) $item->price,
            'qty_ordered'  => (int) $item->qty_ordered,
            'total'        => (int) $item->total,
            'payment_type' => $item->payment_type,
        ])->all();

        $receipt  = new OrderReceiptTotals();
        $subtotal = $receipt->subtotal($lines, []);

        $order->subtotal        = $subtotal;
        $order->discount_amount = (int) $order->items->sum(
            fn (OrderItem $item): int => (int) $item->discount_amount * (int) $item->qty_ordered
        );
        $order->tax_amount = (int) $order->items->sum(
            fn (OrderItem $item): int => (int) $item->tax_amount * (int) $item->qty_ordered
        );
        $order->grand_total = (int) $order->items->sum(
            fn (OrderItem $item): int => $item->payment_type === OrderItemPaymentTypeEnum::PRE_PAYMENT
                ? (int) $item->total
                : ((int) $item->price - (int) $item->discount_amount + (int) $item->tax_amount)
                    * (int) $item->qty_ordered
        );
        $order->prepayment_remainder = $receipt->prepaymentRemainder($lines);
        $order->total_item_count     = $order->items->count();
        $order->total_qty_ordered    = (int) $order->items->sum('qty_ordered');
        $order->save();
    }
}
