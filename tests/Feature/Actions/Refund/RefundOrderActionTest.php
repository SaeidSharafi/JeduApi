<?php

declare(strict_types=1);

use App\Actions\Admin\Refund\RefundOrderAction;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Payment\RefundProcessorInterface;
use App\Data\Admin\Refund\RefundOrderData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\RefundStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Events\RefundCompletedEvent;
use App\Exceptions\Gateway\DigipayException;
use App\Exceptions\RefundValidationException;
use App\Jobs\Provisioning\RevokeEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductDeliveryOption;
use App\Models\Refund;
use App\Services\Fakes\FakeLmsEightService;
use App\Services\OrderStatusService;
use App\Services\Payment\Digipay\Data\RefundResponse;
use App\Services\Payment\Digipay\DigipayAdminService;
use App\Services\Payment\Refund\RefundProcessorFactory;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\EnrollmentRevocationService;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

beforeEach(function (): void {
    Event::fake([RefundCompletedEvent::class]);

    $this->mock(OrderStatusService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('updateEnrollmentStatus')->zeroOrMoreTimes();
        $mock->shouldReceive('updateParentOrderStatus')->zeroOrMoreTimes();
    });
});

// ─── Success Cases ────────────────────────────────────────────────────

it('refunds all refundable items in an order with bank transfer', function (): void {
    // Arrange
    $product1 = ProductDeliveryOption::factory()->create([
        'price'  => 100000,
        'status' => PublicationStatusEnum::PUBLISHED,
    ]);
    $product2 = ProductDeliveryOption::factory()->create([
        'price'  => 200000,
        'status' => PublicationStatusEnum::PUBLISHED,
    ]);

    $order = Order::factory()->withCalculatedTotals([
        ['product_delivery_option_id' => $product1->id, 'price' => 100000, 'total' => 100000],
        ['product_delivery_option_id' => $product2->id, 'price' => 200000, 'total' => 200000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Full order refund',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    // Act
    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    // Assert
    expect($refunds)->toHaveCount(2);

    $sortedItems = $order->items->sortBy('price')->values();

    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $sortedItems[0]->id,
        'amount'        => 100000,
        'status'        => RefundStatusEnum::COMPLETED->value,
    ]);

    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $sortedItems[1]->id,
        'amount'        => 200000,
        'status'        => RefundStatusEnum::COMPLETED->value,
    ]);

    $this->assertDatabaseHas('order_items', [
        'id'             => $sortedItems[0]->id,
        'status'         => OrderItemStatusEnum::REFUNDED->value,
        'total_refunded' => 100000,
    ]);

    Event::assertDispatched(RefundCompletedEvent::class, 2);
});

it('applies deduction percentage to all items', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $data = new RefundOrderData(
        deduction_amount: null,
        deduction_percent: 10, // 10% of each item's price
        skip_gateway: false,
        admin_notes: 'Refund with 10% penalty',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    $sortedItems = $order->items->sortBy('price')->values();

    // Item 1: 100k - 10k = 90k
    $this->assertDatabaseHas('refunds', [
        'order_item_id'    => $sortedItems[0]->id,
        'amount'           => 90000,
        'deduction_amount' => 10000,
    ]);

    // Item 2: 200k - 20k = 180k
    $this->assertDatabaseHas('refunds', [
        'order_item_id'    => $sortedItems[1]->id,
        'amount'           => 180000,
        'deduction_amount' => 20000,
    ]);
});

it('processes full-order Digipay refund with gateway call', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $payment->transactions()->create([
        'transaction_reference' => 'TXN-FULL-REFUND',
        'initiated_at'          => now(),
        'gateway_response'      => [
            'tracking_code'   => 'DGP-ORIGINAL',
            'payment_gateway' => 0,
        ],
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $this->mock(DigipayAdminService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('refund')
            ->once()
            ->with(Mockery::type(Payment::class), 300000)
            ->andReturn(new RefundResponse(statusCode: 0, message: 'OK', trackingCode: 'DGP-FULL-REF'));
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Full Digipay refund',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    expect($refunds)->toHaveCount(2);
    $this->assertDatabaseHas('refunds', [
        'transaction_details->gateway_tracking_code' => 'DGP-FULL-REF',
    ]);

    $storedRefund = Refund::query()->whereKey($refunds->first()->id)->firstOrFail();
    expect($storedRefund->transaction_details)->toMatchArray([
        'gateway_tracking_code' => 'DGP-FULL-REF',
    ]);
});

it('preserves existing transaction details when appending gateway tracking code', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $payment->transactions()->create([
        'transaction_reference' => 'TXN-MERGE-META',
        'initiated_at'          => now(),
        'gateway_response'      => ['tracking_code' => 'DGP-META', 'payment_gateway' => 0],
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $this->mock(DigipayAdminService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('refund')
            ->once()
            ->andReturn(new RefundResponse(statusCode: 0, message: 'OK', trackingCode: 'DGP-MERGED-CODE'));
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Metadata merge test',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);
    $stored  = Refund::query()->whereKey($refunds->first()->id)->firstOrFail();

    expect($stored->transaction_details)->toMatchArray([
        'receiver_name'         => 'John Doe',
        'card_number'           => '1234567812345678',
        'iban'                  => 'DE89370400440532013000',
        'gateway_tracking_code' => 'DGP-MERGED-CODE',
    ]);
});

it('skips gateway when skip_gateway is true', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    // Mock should NOT be called
    $this->mock(DigipayAdminService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('refund');
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: true,
        admin_notes: 'Manual refund',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    $refund = $refunds->first();
    expect($refund->admin_notes)->toContain('[Gateway skipped by Admin');
});

// ─── Validation Cases ─────────────────────────────────────────────────

it('throws exception when no refundable items exist', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    // Mark all items as already refunded
    $order->items->each->update(['status' => OrderItemStatusEnum::REFUNDED]);

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    expect(fn () => (resolve(RefundOrderAction::class))->handle($order, $data))
        ->toThrow(RefundValidationException::class, __('messages.order.refund.no_refundable_items'));
});

it('excludes cancelled items from refund', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $sortedItems = $order->items->sortBy('price')->values();

    $sortedItems[0]->update(['status' => OrderItemStatusEnum::COMPLETED]);
    $sortedItems[1]->update(['status' => OrderItemStatusEnum::CANCELLED]); // Excluded

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Partial refund',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    expect($refunds)->toHaveCount(1)
        ->and($refunds->first()->order_item_id)->toBe($sortedItems[0]->id);
});

it('rejects the whole refund when an item has an in-flight refund request', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $sortedItems = $order->items->sortBy('price')->values();

    // Item 1 (100k) has an in-flight refund, so a full-order refund would be
    // partial; it must abort before any money moves.
    Refund::factory()->create([
        'order_item_id' => $sortedItems[0]->id,
        'status'        => RefundStatusEnum::PENDING,
    ]);

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    expect(fn () => (resolve(RefundOrderAction::class))->handle($order, $data))
        ->toThrow(RefundValidationException::class, __('messages.order.refund.refund_request_exists'));

    expect(Refund::query()->where('status', RefundStatusEnum::COMPLETED->value)->count())->toBe(0);
});

it('skips a previously refunded item and refunds the remaining item', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);
    $sortedItems = $order->items->sortBy('price')->values();
    $sortedItems[0]->update(['status' => OrderItemStatusEnum::REFUNDED]);

    $refunds = (resolve(RefundOrderAction::class))->handle($order, new RefundOrderData());

    expect($refunds)->toHaveCount(1)
        ->and($refunds->first()->order_item_id)->toBe($sortedItems[1]->id);
});

// ─── Digipay Cumulative Cap ──────────────────────────────────────────

it('validates cumulative cap before gateway call for Digipay', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 200000, 'total' => 200000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 300000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    // Already refunded 250k
    Refund::factory()->create([
        'payment_id' => $payment->id,
        'amount'     => 250000,
        'status'     => RefundStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    // 250k + 200k > 300k
    expect(fn () => (resolve(RefundOrderAction::class))->handle($order, $data))
        ->toThrow(RefundValidationException::class, __('validation.custom.refund.exceeds_payment_amount'));
});

// ─── Error Handling ───────────────────────────────────────────────────

it('marks refunds as FAILED when Digipay gateway throws exception', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $payment->transactions()->create([
        'transaction_reference' => 'TXN-FAIL',
        'initiated_at'          => now(),
        'gateway_response'      => ['tracking_code' => 'DGP-FAIL', 'payment_gateway' => 0],
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $this->mock(DigipayAdminService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('refund')
            ->with(Mockery::type(Payment::class), Mockery::type('int'))
            ->andThrow(new DigipayException('Gateway error', 500));
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    try {
        (resolve(RefundOrderAction::class))->handle($order, $data);
    } catch (RefundValidationException $e) {
        // Expected
    }

    // Refund should be marked as FAILED
    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $order->items[0]->id,
        'status'        => RefundStatusEnum::FAILED->value,
    ]);
});

it('validates deduction_amount and deduction_percent conflict', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    // 10% of 100k = 10k, but we pass 15k as amount
    $data = new RefundOrderData(
        deduction_amount: 15000,
        deduction_percent: 10,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    expect(fn () => (resolve(RefundOrderAction::class))->handle($order, $data))
        ->toThrow(RefundValidationException::class, 'deduction amount and percentage conflict');
});

// ─── Non-Gateway Exception from Processor ────────────────────────────

it('re-throws non-RefundGatewayException from Digipay processor', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $payment = $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $payment->transactions()->create([
        'transaction_reference' => 'TXN-GENERIC-ERR',
        'initiated_at'          => now(),
        'gateway_response'      => ['tracking_code' => 'DGP-GEN', 'payment_gateway' => 0],
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    // Mock the factory to return a processor that throws a generic RuntimeException
    $mockProcessor = Mockery::mock(RefundProcessorInterface::class);
    $mockProcessor->shouldReceive('process')
        ->once()
        ->andThrow(new RuntimeException('Unexpected connection timeout'));

    $this->mock(RefundProcessorFactory::class, function (MockInterface $mock) use ($mockProcessor): void {
        $mock->shouldReceive('make')
            ->with(PaymentMethodEnum::DIGIPAY->value)
            ->once()
            ->andReturn($mockProcessor);
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    expect(fn () => (resolve(RefundOrderAction::class))->handle($order, $data))
        ->toThrow(RuntimeException::class, 'Unexpected connection timeout');

    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $order->items[0]->id,
        'status'        => RefundStatusEnum::FAILED->value,
    ]);
});

// ─── Wallet Payment Path ─────────────────────────────────────────────

it('processes wallet payment method for full-order refund', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 50000, 'total' => 50000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::WALLET,
        'amount'      => 50000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $mockProcessor = Mockery::mock(RefundProcessorInterface::class);
    $mockProcessor->shouldReceive('process')
        ->once()
        ->andReturnNull();

    $this->mock(RefundProcessorFactory::class, function (MockInterface $mock) use ($mockProcessor): void {
        $mock->shouldReceive('make')
            ->with(PaymentMethodEnum::WALLET->value)
            ->once()
            ->andReturn($mockProcessor);
    });

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Wallet refund',
        receiver_name: null,
        card_number: null,
        iban: null,
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    expect($refunds)->toHaveCount(1);
    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $order->items[0]->id,
        'status'        => RefundStatusEnum::COMPLETED->value,
    ]);
});

// ─── Edge Cases: calculateAmountPaidForItem ──────────────────────────

it('uses order_item total when balance_due is greater than zero', function (): void {
    // Create order where balance_due > 0 (item.total < amount from calculated formula)
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'prepayment_amount' => 80000, 'payment_type' => 'pre_payment', 'total' => 80000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 80000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    // balance_due > 0, so calculateAmountPaidForItem returns $orderItem->total (80000)
    expect($refunds)->toHaveCount(1);
    $this->assertDatabaseHas('refunds', [
        'order_item_id' => $order->items[0]->id,
        'amount'        => 80000, // total, not price
    ]);
});

// ─── Edge Cases: calculateItemDeduction ──────────────────────────────

it('returns zero deduction when both deduction_amount and deduction_percent are null', function (): void {
    $order = Order::factory()->withCalculatedTotals([
        ['price' => 100000, 'total' => 100000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $data = new RefundOrderData(
        deduction_amount: null,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Test',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    $this->assertDatabaseHas('refunds', [
        'order_item_id'    => $order->items[0]->id,
        'amount'           => 100000,
        'deduction_amount' => 0,
    ]);
});

// ─── Provider revocation ─────────────────────────────────────────────

it('revokes lms eight access through the provider when the order is refunded', function (): void {
    Queue::fake([RevokeEnrollmentProviderJob::class]);

    $fake = new FakeLmsEightService();
    $fake->grantCourseAccess('nc1', '88', new AccessWindow(null, null), 'seed');
    app()->instance(LmsEightClientContract::class, $fake);

    $option = ProductDeliveryOption::factory()->create([
        'price'            => 100000,
        'status'           => PublicationStatusEnum::PUBLISHED,
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
        'details_json'     => ['lms_course_id' => 88],
    ]);

    $order = Order::factory()->withCalculatedTotals([
        ['product_delivery_option_id' => $option->id, 'price' => 100000, 'total' => 100000],
    ])->create();

    $order->payments()->create([
        'customer_id' => $order->customer_id,
        'method'      => PaymentMethodEnum::BANK_TRANSFER,
        'amount'      => 100000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    $order->items->each->update(['status' => OrderItemStatusEnum::COMPLETED]);

    $item       = $order->items->sole();
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $item->id,
        'order_id'                   => $order->id,
        'customer_id'                => $order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
    ]);
    $enrollment->forceFill([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [[
                'provider'   => 'lms_eight',
                'applicable' => true,
                'readiness'  => 'ready',
            ]],
            'status' => 'healthy',
        ],
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc1', 'lms_course_id' => 88],
        ]]],
    ])->saveQuietly();

    $data = new RefundOrderData(
        deduction_amount: 0,
        deduction_percent: null,
        skip_gateway: false,
        admin_notes: 'Full order refund',
        receiver_name: 'John Doe',
        card_number: '1234567812345678',
        iban: 'DE89370400440532013000',
    );

    $refunds = (resolve(RefundOrderAction::class))->handle($order, $data);

    expect($refunds)->toHaveCount(1);

    // Run the revocation job the refund action dispatched, as a worker would.
    $job = Queue::pushed(RevokeEnrollmentProviderJob::class)->sole();
    $job->handle(
        app(ProvisioningAttemptService::class),
        app(ProvisioningProviderRegistry::class),
        app(EnrollmentRevocationService::class),
    );

    expect($fake->listActiveCourses('nc1', 'after'))->toBeEmpty()
        ->and($enrollment->fresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::REVOKED);
});
