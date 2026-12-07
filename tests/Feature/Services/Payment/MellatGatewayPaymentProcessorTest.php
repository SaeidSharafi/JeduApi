<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Payment;

use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Events\PaymentCompletedEvent;
use App\Exceptions\CustomValidationException;
use App\Exceptions\Gateway\MellatException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\MellatGatewayPaymentProcessor;
use App\Services\Payment\SoapClientFactory;
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Exception;
use Illuminate\Support\Facades\Event;
use Mockery;
use SoapClient;
use SoapFault;

beforeEach(function (): void {
    config()->set('payments.mellat.config.test_mode', true);
    config()->set('payments.mellat.test_server_url', 'https://mellat.test/wsdl');
    config()->set('payments.mellat.test_gateway_url', 'https://mellat.test/redirect');
    config()->set('payments.mellat.config.terminal_id', '123456');
    config()->set('payments.mellat.config.username', 'merchant');
    config()->set('payments.mellat.config.password', 'secret');
    config()->set('payments.mellat.callback_url', 'https://callback.test/mellat');
});

describe('MellatGatewayPaymentProcessor', function (): void {
    it('reports its supported payment method and redirect behavior', function (): void {
        $factory   = Mockery::mock(SoapClientFactory::class);
        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        expect($processor->canHandle(PaymentMethodEnum::MELLAT_GATEWAY))->toBeTrue()
            ->and($processor->canHandle(PaymentMethodEnum::BANK_TRANSFER))->toBeFalse()
            ->and($processor->requiresRedirect())->toBeTrue();
    });

    it('initiates Mellat payment and returns redirect details', function (): void {
        $user = User::factory()->create();

        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);
        $payment = Payment::factory()->create([
            'customer_id' => $user->id,
            'order_id'    => $order->id,
            'amount'      => 520_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
        ]);
        $soapClient = Mockery::mock(SoapClient::class);
        $factory    = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->with('https://mellat.test/wsdl')
            ->andReturn($soapClient);

        $refId  = 'REF123456789';
        $amount = 520_000;
        $soapClient->shouldReceive('bpPayRequest')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($amount): bool {
                // orderId now uses generated transaction reference, so we only assert amount
                return $payload['amount']  === $amount
                    && $payload['payerId'] === 0
                    && is_string($payload['orderId'])
                    && ctype_digit($payload['orderId'])
                    && (int) $payload['orderId'] > 0;
            }))
            ->andReturn((object) ['return' => '0,'.$refId]);

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        $result = $processor->process($payment);

        expect($result->requiresRedirect())->toBeTrue()
            ->and($result->redirect_url)->toBe('https://mellat.test/redirect')
            ->and($result->redirect_data)->toBe(['RefId' => $refId])
            ->and($result->payment->status)->toBe(PaymentStatusEnum::PENDING)
            ->and($result->payment->transactions()->count())->toBe(1);
    });

    it('sends the configured payer id to Mellat', function (): void {
        config()->set('payments.mellat.config.payer_id', '7001');

        $payment = Payment::factory()->create([
            'amount' => 100_000,
            'method' => PaymentMethodEnum::MELLAT_GATEWAY,
            'status' => PaymentStatusEnum::PENDING,
        ]);
        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')
            ->once()
            ->with(Mockery::on(fn (array $payload): bool => $payload['payerId'] === 7001))
            ->andReturn((object) ['return' => '0,REF-PAYER']);
        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')->once()->andReturn($soapClient);
        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        $result = $processor->process($payment);

        expect($result->redirect_data)->toBe(['RefId' => 'REF-PAYER']);
    });

    it('uses a fresh reference after Mellat rejects a duplicate', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY,
            'status' => PaymentStatusEnum::PENDING,
        ]);
        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')->twice()->andReturn(
            (object) ['return' => '41'],
            (object) ['return' => '0,REF-RETRY'],
        );
        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')->twice()->andReturn($soapClient);
        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        $result       = $processor->process($payment);
        $transactions = $payment->transactions()->orderBy('id')->get();

        expect($result->redirect_data)->toBe(['RefId' => 'REF-RETRY']);
        expect($payment->fresh()->status)->toBe(PaymentStatusEnum::PENDING);
        expect($transactions)->toHaveCount(2);
        expect($transactions[0]->status)->toBe(PaymentTransactionStatusEnum::FAILED);
        expect($transactions[0]->error_code)->toBe('41');
        expect($transactions[1]->status)->toBe(PaymentTransactionStatusEnum::INITIATED);
        expect($transactions[1]->transaction_reference)->not->toBe($transactions[0]->transaction_reference);
        foreach ($transactions as $transaction) {
            expect($transaction->gateway_request['orderId'])->toBe($transaction->transaction_reference);
        }
        expect($payment->fresh()->last_gateway_reference)->toBe($transactions[1]->transaction_reference);
    });

    it('stops after three Mellat duplicate rejections', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY,
            'status' => PaymentStatusEnum::PENDING,
        ]);
        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')->times(3)->andReturn((object) ['return' => '41']);
        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')->times(3)->andReturn($soapClient);
        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        expect(fn () => $processor->process($payment))->toThrow(MellatException::class);
        expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED);
        expect($payment->transactions()->count())->toBe(3);
        expect($payment->transactions()->where('status', PaymentTransactionStatusEnum::FAILED)->count())->toBe(3);
    });

    it('throws validation exception when Mellat gateway cannot be reached', function (): void {
        $user  = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);

        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')
            ->once()
            ->andThrow(new SoapFault('Server', 'error'));

        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->andReturn($soapClient);

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $payment   = Payment::factory()->create([
            'customer_id' => $user->id,
            'order_id'    => $order->id,
            'amount'      => 120_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
        ]);

        expect(fn (): PaymentProcessResultData => $processor->process($payment))
            ->toThrow(CustomValidationException::class);
        $payment->refresh();
        // A transport failure is not a confirmed decline; the attempt stays
        // PENDING so a refreshed order cannot offer a blind retry.
        expect($order->payments()->count())->toBe(1)
            ->and($payment->status)->toBe(PaymentStatusEnum::PENDING);
    });
    it('throws validation exception when Mellat gateway return invalid response', function (): void {
        $user  = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);

        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')
            ->once()
            ->andReturn((object) ['invalid' => 'INVALID_RESPONSE']);

        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->andReturn($soapClient);

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $payment   = Payment::factory()->create([
            'customer_id' => $user->id,
            'order_id'    => $order->id,
            'amount'      => 120_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
        ]);

        expect(fn (): PaymentProcessResultData => $processor->process($payment))
            ->toThrow(MellatException::class);

        $payment->refresh();
        // A malformed response cannot confirm the outcome, so it stays PENDING.
        expect($order->payments()->count())->toBe(1)
            ->and($payment->status)->toBe(PaymentStatusEnum::PENDING);
    });

    it('throws Mellat exception when gateway response is invalid', function (): void {
        $user  = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);

        $soapClient = Mockery::mock(SoapClient::class);
        $soapClient->shouldReceive('bpPayRequest')
            ->once()
            ->andReturn((object) ['return' => '12']);

        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->andReturn($soapClient);

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $payment   = Payment::factory()->create([
            'customer_id' => $user->id,
            'order_id'    => $order->id,
            'amount'      => 90_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
        ]);

        expect(fn (): PaymentProcessResultData => $processor->process($payment))
            ->toThrow(MellatException::class, '12');

        $payment->refresh();
        expect($order->payments()->count())->toBe(1)
            ->and($payment->status)->toBe(PaymentStatusEnum::FAILED);
    });

    it('verifies successful Mellat callback and dispatches completion event', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        $user  = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);

        $transactionRef = 'TXN-SUCCESS-123';
        $payment        = Payment::factory()->create([
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'amount'      => 520_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
            'data'        => [],
        ]);
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => ['RefId' => 'REF123456789'],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $settleClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->twice()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient, $settleClient);

        // Verify request should use transaction reference as orderId
        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->with(Mockery::on(function (array $params) use ($transactionRef): bool {
                return $params['orderId']         === $transactionRef
                    && $params['saleOrderId']     === $transactionRef
                    && $params['saleReferenceId'] === 'SALE-REF-123';
            }))
            ->andReturn((object) ['return' => '0']);

        $settleClient->shouldReceive('bpSettleRequest')
            ->once()
            ->with(Mockery::on(function (array $params) use ($transactionRef): bool {
                return $params['orderId']         === $transactionRef
                    && $params['saleOrderId']     === $transactionRef
                    && $params['saleReferenceId'] === 'SALE-REF-123';
            }))
            ->andReturn((object) ['return' => '0']);

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF123456789',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF-123',
            'FinalAmount'     => 520_000,
        ];

        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        expect($updatedPayment->status)->toBe(PaymentStatusEnum::COMPLETED)
            ->and($updatedPayment->last_gateway_reference)->toBe('SALE-REF-123');

        // Verify transaction was updated
        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::COMPLETED->value)
            ->and($transaction->completed_at)->not->toBeNull();

        Event::assertDispatched(PaymentCompletedEvent::class, function (PaymentCompletedEvent $event) use ($updatedPayment): bool {
            return $event->payment->is($updatedPayment);
        });
    });

    it('throws exception when no transaction found for payment', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);

        $processor = new MellatGatewayPaymentProcessor(
            Mockery::mock(SoapClientFactory::class),
            app(PaymentTransactionReferenceService::class),
            app(SettingsService::class),
        );

        expect(fn (): Payment => $processor->verify($payment, [
            'RefId'           => 'REF123',
            'ResCode'         => '0',
            'SaleOrderId'     => 'TXN-123',
            'SaleReferenceId' => 'SALE-REF',
        ]))->toThrow(Exception::class, 'Transaction not found for reference: TXN-123');
    });

    it('treats settlement code 45 (already settled) as success', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        $user  = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id'            => $user->id,
            'customer_email'         => $user->email,
            'customer_phone'         => $user->phone,
            'customer_first_name'    => $user->first_name,
            'customer_last_name'     => $user->last_name,
            'customer_snapshot_json' => $user->toArray(),
        ]);

        $transactionRef = 'TXN-ALREADY-SETTLED';
        $payment        = Payment::factory()->create([
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'amount'      => 520_000,
            'method'      => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status'      => PaymentStatusEnum::PENDING->value,
            'data'        => [],
        ]);
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $settleClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->twice()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient, $settleClient);

        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->andReturn((object) ['return' => '0']);
        $settleClient->shouldReceive('bpSettleRequest')
            ->once()
            ->andReturn((object) ['return' => '45']); // 45 = Transaction already settled

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF123456789',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF-456',
            'FinalAmount'     => 520_000,
        ];

        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        expect($updatedPayment->status)->toBe(PaymentStatusEnum::COMPLETED)
            ->and($updatedPayment->last_gateway_reference)->toBe('SALE-REF-456');

        Event::assertDispatched(PaymentCompletedEvent::class, function (PaymentCompletedEvent $event) use ($updatedPayment): bool {
            return $event->payment->is($updatedPayment);
        });
    });

    it('marks payment as failed when Mellat returns an error code', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $payment->transactions()->create([
            'transaction_reference' => 'TXN-FAIL',
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['dummy' => true],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldNotReceive('create');

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF-FAIL',
            'ResCode'         => '12',
            'SaleOrderId'     => 'TXN-FAIL',
            'SaleReferenceId' => 'SALE-REF-456',
        ];

        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        expect($updatedPayment->status)->toBe(PaymentStatusEnum::FAILED);
        Event::assertNothingDispatched();
    });

    it('marks payment as failed when FinalAmount mismatches payment amount', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        // Arrange
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'amount' => 500_000,
            'data'   => [],
        ]);
        $payment->transactions()->create([
            'transaction_reference' => 'TXN-AMT-MM',
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => 'TXN-AMT-MM'],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        // Factory should NOT be called — amount mismatch is checked before SOAP calls
        $factory = Mockery::mock(SoapClientFactory::class);
        $factory->shouldNotReceive('create');

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF-MM',
            'ResCode'         => '0',
            'SaleOrderId'     => 'TXN-AMT-MM',
            'SaleReferenceId' => 'SALE-REF-MM',
            'FinalAmount'     => 400_000, // Does NOT match payment->amount (500_000)
        ];

        // Act
        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        // Assert
        expect($updatedPayment->status)->toBe(PaymentStatusEnum::FAILED);

        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->error_message)->toContain('Amount mismatch')
            ->and($transaction->error_message)->toContain('500000')
            ->and($transaction->error_message)->toContain('400000')
            ->and($transaction->completed_at)->not->toBeNull()
            ->and($transaction->gateway_response['RefId'])->toBe('REF-MM')
            ->and($transaction->gateway_response['ResCode'])->toBe('0')
            ->and($transaction->gateway_response['SaleOrderId'])->toBe('TXN-AMT-MM')
            ->and($transaction->gateway_response['SaleReferenceId'])->toBe('SALE-REF-MM')
            ->and($transaction->gateway_response['FinalAmount'])->toBe(400_000);

        Event::assertNothingDispatched();
    });

    it('marks payment as failed when callback data is missing required fields', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $payment->transactions()->create([
            'transaction_reference' => 'TXN-MISSING',
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['dummy' => true],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $processor = new MellatGatewayPaymentProcessor(Mockery::mock(SoapClientFactory::class),
            app(PaymentTransactionReferenceService::class),
            app(SettingsService::class));

        // Missing RefId and ResCode
        expect(fn (): Payment => $processor->verify($payment, []))
            ->toThrow(MellatException::class);

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatusEnum::FAILED);

        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->completed_at)->not->toBeNull()
            ->and($transaction->error_message)->not->toBeNull();
    });

    it('marks payment as failed when settlement is unsuccessful', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $transactionRef = 'TXN-SETTLE-FAIL';
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $settleClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->twice()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient, $settleClient);

        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->andReturn((object) ['return' => '0']);
        $settleClient->shouldReceive('bpSettleRequest')
            ->once()
            ->andReturn((object) ['return' => '1']); // Error code 1

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF123',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF',
            'FinalAmount'     => $payment->amount,
        ];

        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        expect($updatedPayment->status)->toBe(PaymentStatusEnum::FAILED);

        // Check transaction record for failure details
        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->error_message)->toContain('Settlement failed');

        Event::assertNothingDispatched();
    });

    it('marks payment as failed when verification result is negative', function (): void {
        Event::fake([PaymentCompletedEvent::class]);

        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $transactionRef = 'TXN-VERIFY-NEG';
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient);

        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->andReturn((object) ['return' => '1']); // Verification failed

        $processor    = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));
        $callbackData = [
            'RefId'           => 'REF123',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF',
            'FinalAmount'     => $payment->amount,
        ];

        $pendingPayment = Payment::query()->findOrFail($payment->id);
        $updatedPayment = $processor->verify($pendingPayment, $callbackData);

        expect($updatedPayment->status)->toBe(PaymentStatusEnum::FAILED);

        // Check transaction record for failure details
        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->error_message)->toContain('Gateway verification failed');

        Event::assertNothingDispatched();
    });

    it('rethrows Mellat exception when verification SOAP call fails', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $transactionRef = 'TXN-VERIFY-ERR';
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient);

        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->andThrow(new SoapFault('Server', 'Connection timeout'));

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        expect(fn (): Payment => $processor->verify($payment, [
            'RefId'           => 'REF123',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF',
            'FinalAmount'     => $payment->amount,
        ]))->toThrow(MellatException::class);

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatusEnum::FAILED);

        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->error_message)->not->toBeNull();
    });

    it('rethrows Mellat exception when settlement SOAP call fails', function (): void {
        $payment = Payment::factory()->create([
            'method' => PaymentMethodEnum::MELLAT_GATEWAY->value,
            'status' => PaymentStatusEnum::PENDING->value,
            'data'   => [],
        ]);
        $transactionRef = 'TXN-SETTLE-ERR';
        $payment->transactions()->create([
            'transaction_reference' => $transactionRef,
            'attempt_number'        => 1,
            'status'                => PaymentTransactionStatusEnum::INITIATED->value,
            'gateway_request'       => ['orderId' => $transactionRef],
            'gateway_response'      => [],
            'initiated_at'          => now(),
        ]);

        $verifyClient = Mockery::mock(SoapClient::class);
        $settleClient = Mockery::mock(SoapClient::class);
        $factory      = Mockery::mock(SoapClientFactory::class);
        $factory->shouldReceive('create')
            ->twice()
            ->with('https://mellat.test/wsdl')
            ->andReturn($verifyClient, $settleClient);

        $verifyClient->shouldReceive('bpVerifyRequest')
            ->once()
            ->andReturn((object) ['return' => '0']);
        $settleClient->shouldReceive('bpSettleRequest')
            ->once()
            ->andThrow(new SoapFault('Server', 'Settlement service unavailable'));

        $processor = new MellatGatewayPaymentProcessor($factory, app(PaymentTransactionReferenceService::class), app(SettingsService::class));

        expect(fn (): Payment => $processor->verify($payment, [
            'RefId'           => 'REF123',
            'ResCode'         => '0',
            'SaleOrderId'     => $transactionRef,
            'SaleReferenceId' => 'SALE-REF',
            'FinalAmount'     => $payment->amount,
        ]))->toThrow(MellatException::class);

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatusEnum::FAILED);

        $transaction = $payment->transactions()->latest()->first();
        expect($transaction->status->value)->toBe(PaymentTransactionStatusEnum::FAILED->value)
            ->and($transaction->error_message)->not->toBeNull();
    });
});
