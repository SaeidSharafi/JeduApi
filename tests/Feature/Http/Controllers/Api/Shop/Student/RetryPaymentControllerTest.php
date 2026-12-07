<?php

declare(strict_types=1);

use App\Contracts\Payment\PaymentProcessorContract;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Wallet\TransactionSourceEnum;
use App\Enums\Wallet\WalletStatusEnum;
use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Exceptions\Wallet\WalletNotActive;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Payment\PaymentProcessorFactory;
use Illuminate\Http\Client\ConnectionException;

use function Pest\Laravel\postJson;

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->customer($this->user);
    // Use automatically created wallet
    $this->wallet = $this->user->wallet;
    $this->wallet->update(['balance' => 500000]);
});

it('returns the exact shortfall before creating a payment', function (int $balance, int $available, int $shortfall): void {
    $this->wallet->update(['balance' => $balance]);
    $order = Order::factory()->create([
        'customer_id' => $this->user->id,
        'status'      => OrderStatusEnum::PENDING,
        'grand_total' => 1000000,
    ]);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value]
    );

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['wallet_balance'])
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.order_id', (string) $order->increment_id)
        ->assertJsonPath('data.payment_id', null)
        ->assertJsonPath('data.error_code', 'INSUFFICIENT_WALLET_BALANCE')
        ->assertJsonPath('data.can_retry', false)
        ->assertJsonMissingPath('metadata.order_id');

    $response->assertJson([
        'message' => __('validation.custom.insufficient_balance'),
        'errors'  => [
            'wallet_balance' => __('validation.custom.insufficient_balance'),
        ],
        'metadata' => [
            'available_balance' => $available,
            'required_balance'  => 1000000,
            'shortfall'         => $shortfall,
        ],
    ]);

    // The pre-flight rejection must not create a payment attempt.
    $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
})->with([
    'empty wallet'    => [0, 0, 1000000],
    'partial balance' => [750000, 750000, 250000],
    'half balance'    => [500000, 500000, 500000],
]);

it('rejects retry payment for an inactive wallet with the existing authorized order ID', function (): void {
    $this->wallet->update(['status' => WalletStatusEnum::CLOSED]);
    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'status'                 => OrderStatusEnum::PENDING,
        'grand_total'            => 1000000,
    ]);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $response->assertUnprocessable()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.order_id', (string) $order->increment_id)
        ->assertJsonPath('data.payment_id', null)
        ->assertJsonPath('data.error_code', 'WALLET_NOT_ACTIVE')
        ->assertJsonPath('data.can_retry', false);
    $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
});

it('returns a saved-order 409 and persists a terminal failed payment after wallet debit shortfall', function (): void {
    $this->wallet->update(['balance' => 1000000]);
    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'status'                 => OrderStatusEnum::PENDING,
        'grand_total'            => 1000000,
    ]);

    $processor   = Mockery::mock(PaymentProcessorContract::class);
    $processCall = 0;
    $processor->shouldReceive('process')->twice()->andReturnUsing(function (App\Models\Payment $payment) use (&$processCall, $order): PaymentProcessResultData {
        if ($processCall++ === 0) {
            throw new WalletInsufficientBalanceException(
                availableBalance: 0,
                requiredBalance: 1000000,
                shortfall: 1000000,
                sourceType: TransactionSourceEnum::ORDER,
                sourceId: $order->id,
            );
        }

        return PaymentProcessResultData::pendingWithRedirect($payment, 'https://gateway.example.test/pay');
    });
    $factory = Mockery::mock(PaymentProcessorFactory::class);
    $factory->shouldReceive('make')->with(PaymentMethodEnum::WALLET)->twice()->andReturn($processor);
    app()->instance(PaymentProcessorFactory::class, $factory);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $response->assertStatus(409)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.order_id', (string) $order->increment_id)
        ->assertJsonPath('data.error_code', 'INSUFFICIENT_WALLET_BALANCE')
        ->assertJsonPath('data.can_retry', true)
        ->assertJsonPath('metadata.shortfall', 1000000);
    $failedPaymentId = $response->json('data.payment_id');
    expect($failedPaymentId)->toBeString();
    $this->assertDatabaseHas('payments', ['uuid' => $failedPaymentId, 'status' => 'failed']);
    expect($order->fresh()->payments)->toHaveCount(1);

    $retry = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $retry->assertOk()->assertJsonPath('data.requires_redirect', true);
    expect($order->fresh()->payments)->toHaveCount(2);
});

it('persists an inactive-wallet processor rejection as a failed saved payment', function (): void {
    $this->wallet->update(['balance' => 1000000]);
    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'status'                 => OrderStatusEnum::PENDING,
        'grand_total'            => 1000000,
    ]);

    $processor = Mockery::mock(PaymentProcessorContract::class);
    $processor->shouldReceive('process')->once()->andThrow(new WalletNotActive());
    $factory = Mockery::mock(PaymentProcessorFactory::class);
    $factory->shouldReceive('make')->with(PaymentMethodEnum::WALLET)->once()->andReturn($processor);
    app()->instance(PaymentProcessorFactory::class, $factory);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $response->assertStatus(409)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error_code', 'WALLET_NOT_ACTIVE')
        ->assertJsonPath('data.can_retry', true);

    $paymentId = $response->json('data.payment_id');
    expect($paymentId)->toBeString();
    $this->assertDatabaseHas('payments', ['uuid' => $paymentId, 'status' => 'failed']);
});

it('does not overwrite a completed payment when terminalizing a local wallet failure', function (): void {
    $this->wallet->update(['balance' => 1000000]);
    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'status'                 => OrderStatusEnum::PENDING,
        'grand_total'            => 1000000,
    ]);

    $processor = Mockery::mock(PaymentProcessorContract::class);
    $processor->shouldReceive('process')->once()->andReturnUsing(function (App\Models\Payment $payment): PaymentProcessResultData {
        // Simulate the debit completing on another connection just before this
        // attempt reports the shortfall.
        $payment->update(['status' => PaymentStatusEnum::COMPLETED]);

        throw new WalletInsufficientBalanceException(
            availableBalance: 0,
            requiredBalance: 1000000,
            shortfall: 1000000,
            sourceType: TransactionSourceEnum::ORDER,
            sourceId: $payment->order_id,
        );
    });
    $factory = Mockery::mock(PaymentProcessorFactory::class);
    $factory->shouldReceive('make')->with(PaymentMethodEnum::WALLET)->once()->andReturn($processor);
    app()->instance(PaymentProcessorFactory::class, $factory);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $response->assertOk()
        ->assertJsonPath('data.payment.status', 'completed');

    $payment = $order->fresh()->payments()->sole();
    expect($payment->status)->toBe(PaymentStatusEnum::COMPLETED);
});

it('allows retrying after an ambiguous initiation, keeping the warning state', function (): void {
    $this->wallet->update(['balance' => 2000000]);
    $order = Order::factory()->create([
        'customer_id'            => $this->user->id,
        'status'                 => OrderStatusEnum::PENDING,
        'grand_total'            => 1000000,
    ]);

    $firstAttempt = true;
    $processor    = Mockery::mock(PaymentProcessorContract::class);
    $processor->shouldReceive('process')->twice()->andReturnUsing(function (App\Models\Payment $payment) use (&$firstAttempt): PaymentProcessResultData {
        if ($firstAttempt) {
            $firstAttempt = false;

            throw new ConnectionException('gateway timeout');
        }

        return PaymentProcessResultData::pendingWithRedirect($payment, 'https://gateway.example.test/pay-again');
    });
    $factory = Mockery::mock(PaymentProcessorFactory::class);
    $factory->shouldReceive('make')->with(PaymentMethodEnum::WALLET)->twice()->andReturn($processor);
    app()->instance(PaymentProcessorFactory::class, $factory);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $response->assertStatus(504)
        ->assertJsonPath('data.status', 'unknown')
        ->assertJsonPath('data.can_retry', false);

    $payment = $order->fresh()->payments()->sole();
    expect($payment->status)->toBe(PaymentStatusEnum::PENDING);

    // The flag is advisory: the shop warns the customer but never withholds
    // another attempt, because only bank verification can settle a payment.
    $this->getJson(route('api.v1.shop.student.orders.show', $order->increment_id))
        ->assertOk()
        ->assertJsonPath('data.payment_attempt_unresolved', true)
        ->assertJsonPath('data.unresolved_payment_id', $payment->uuid);

    $retry = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value],
    );

    $retry->assertOk()
        ->assertJsonPath('data.requires_redirect', true);
    expect($order->fresh()->payments()->count())->toBe(2);
});

it('processes payment successfully when wallet has sufficient balance', function (): void {
    // Update wallet with sufficient balance
    $this->wallet->update(['balance' => 1500000]);

    $order = Order::factory()->create([
        'customer_id' => $this->user->id,
        'status'      => OrderStatusEnum::PENDING,
        'grand_total' => 1000000,
    ]);

    $response = postJson(
        route('api.v1.shop.student.orders.retry-payment', $order->increment_id),
        ['payment_method' => PaymentMethodEnum::WALLET->value]
    );

    $response->assertOk();
    $response->assertJsonStructure([
        'message',
        'data' => [
            'payment',
            'requires_redirect',
        ],
    ]);

    // Verify wallet balance was deducted
    $this->wallet->refresh();
    expect($this->wallet->balance)->toBe(500000);
});
