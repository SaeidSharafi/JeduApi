<?php

declare(strict_types=1);

use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Order;

use function Pest\Laravel\getJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(App\Actions\Admin\Refund\RefundOrderAction::class);

it('returns the per-line deduction the submitted percentage would retain', function (): void {
    $this->authorized_user([PermissionEnum::REFUND_CREATE->value]);

    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000, 'status' => OrderItemStatusEnum::PENDING->value],
    ])->create();

    getJson("/api/v1/admin/orders/{$order->id}/refund-preview?deduction_percent=10")
        ->assertOk()
        ->assertJsonPath('data.order_id', $order->id)
        ->assertJsonPath('data.base_value', 100000)
        ->assertJsonPath('data.paid_value', 100000)
        ->assertJsonPath('data.deduction_amount', 10000)
        ->assertJsonPath('data.refund_amount', 90000)
        ->assertJsonPath('data.units.0.deduction_amount', 10000)
        ->assertJsonPath('data.units.0.refund_amount', 90000)
        ->assertJsonPath('data.units.0.lines.0.deduction_amount', 10000)
        ->assertJsonPath('data.units.0.lines.0.refund_amount', 90000);
});

it('rejects a conflicting amount and percentage pair like the refund itself', function (): void {
    $this->authorized_user([PermissionEnum::REFUND_CREATE->value]);

    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000, 'status' => OrderItemStatusEnum::PENDING->value],
    ])->create();

    getJson("/api/v1/admin/orders/{$order->id}/refund-preview?deduction_percent=10&deduction_amount=5000")
        ->assertStatus(422)
        ->assertJsonFragment(['message' => __('messages.order.refund.deduction_conflict')]);
});

it('requires the refund create permission', function (): void {
    $this->authorized_user([PermissionEnum::ORDER_VIEW_ANY->value]);

    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000, 'status' => OrderItemStatusEnum::PENDING->value],
    ])->create();

    getJson("/api/v1/admin/orders/{$order->id}/refund-preview?deduction_percent=10")
        ->assertForbidden();
});
