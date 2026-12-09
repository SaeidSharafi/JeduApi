<?php

declare(strict_types=1);

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Enums\System\SettingKeyEnum;
use App\Events\PaymentCompletedEvent;
use App\Exceptions\Gateway\PaymentGatewayRejectedException;
use App\Models\Payment;
use App\Services\Payment\AcecrLegacyGatewayPaymentProcessor;
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

mutates(AcecrLegacyGatewayPaymentProcessor::class);

beforeEach(function (): void {
    config(['payments.acecr_legacy' => [
        'server_url'      => 'https://acecr.test/Mellat',
        'gateway_url'     => 'https://bpm.shaparak.ir/pgwchannel/startpay.mellat',
        'additional_data' => '',
    ]]);
    config(['payments.acecr_legacy.config.terminal_id' => '1510009600101161']);
    URL::forceScheme('https');
    Http::preventStrayRequests();
    $this->freezeTime();
});

function acecrLegacyPayment(): Payment
{
    return Payment::factory()->create([
        'method' => PaymentMethodEnum::ACECR_LEGACY_GATEWAY,
        'amount' => 10000,
        'status' => PaymentStatusEnum::PENDING,
    ]);
}

function acecrLegacyCallback(Payment $payment, ?string $refId = 'REF-123'): array
{
    $transaction = $payment->transactions()->first();

    $callback = [
        'SaleOrderId'     => $transaction->transaction_reference,
        'SaleReferenceId' => 'SALE-456',
        'ResCode'         => '0',
    ];

    if ($refId !== null) {
        $callback['RefId'] = $refId;
    }

    return $callback;
}

it('initiates payment with a gateway-issued order id without executing returned HTML', function (): void {
    $payment = acecrLegacyPayment();
    Http::fake([
        'https://acecr.test/Mellat/GenerateOrderID' => Http::response('1234567890123456789', 200, ['Content-Type' => 'text/plain']),
        'https://acecr.test/Mellat/ProceedPayment'  => Http::response(
            "<script>postRefId('REF-123','https://bpm.shaparak.ir/pgwchannel/startpay.mellat');</script>",
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $result      = app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment);
    $transaction = $payment->transactions()->sole();

    expect($transaction->transaction_reference)->toBe('1234567890123456789');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url()                                             === 'https://acecr.test/Mellat/ProceedPayment'
        && $request->data()                                            === [
            'returnurl'      => route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]),
            'description'    => '',
            'price'          => 10000,
            'orderId'        => '1234567890123456789',
            'additionaldata' => 'ResNumber : 1234567890123456789',
            'merchantID'     => 'Integrated:1510009600101161',
        ]);
    expect($result->redirect_method)->toBe('POST')
        ->and($result->redirect_url)->toBe('https://bpm.shaparak.ir/pgwchannel/startpay.mellat')
        ->and($result->redirect_data)->toBe(['RefId' => 'REF-123'])
        ->and($transaction->gateway_response)->toBe(['RefId' => 'REF-123'])
        ->and($payment->fresh()->status)->toBe(PaymentStatusEnum::PENDING);
});

it('sends the configured additionaldata override when one is set', function (): void {
    app(SettingsService::class)->set(SettingKeyEnum::ACECR_LEGACY, [
        'config' => [
            'terminal_id'     => '1510009600101161',
            'additional_data' => 'Tehran branch',
        ],
    ]);

    $payment = acecrLegacyPayment();
    Http::fake([
        'https://acecr.test/Mellat/GenerateOrderID' => Http::response('1234567890123456789'),
        'https://acecr.test/Mellat/ProceedPayment'  => Http::response(
            "<script>postRefId('REF-123','https://bpm.shaparak.ir/pgwchannel/startpay.mellat');</script>",
            200,
        ),
    ]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acecr.test/Mellat/ProceedPayment'
        && $request->data()['additionaldata']                       === 'Tehran branch'
        && $request->data()['merchantID']                           === 'Integrated:1510009600101161');
});

it('fails the attempt when the gateway cannot mint an order id', function (): void {
    $payment = acecrLegacyPayment();
    Http::fake(['https://acecr.test/Mellat/GenerateOrderID' => Http::response('unavailable', 503)]);

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment))
        ->toThrow(PaymentGatewayRejectedException::class, __('payment_gateways.acecr_legacy.errors.order_id_failed', [
            'status' => 503,
            'detail' => ': unavailable',
        ]));
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($payment->transactions()->count())->toBe(0);
});

it('surfaces the provider rejection body when initiation fails', function (): void {
    $payment   = acecrLegacyPayment();
    $rejection = '"دامنه بازگشت برای پرداخت واقعی فعال نیست"';

    Http::fake([
        'https://acecr.test/Mellat/GenerateOrderID' => Http::response('1234567890123456789'),
        'https://acecr.test/Mellat/ProceedPayment'  => Http::response($rejection, 400),
    ]);

    $expected = __('payment_gateways.acecr_legacy.errors.initiation_failed', [
        'status' => 400,
        'detail' => ': '.$rejection,
    ]);

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment))
        ->toThrow(PaymentGatewayRejectedException::class, $expected);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($payment->transactions()->sole()->error_message)
        ->toContain($rejection);
});

it('keeps the provider reason when a 200 answer carries no RefId', function (): void {
    $payment = acecrLegacyPayment();
    Http::fake([
        'https://acecr.test/Mellat/GenerateOrderID' => Http::response('1234567890123456789'),
        'https://acecr.test/Mellat/ProceedPayment'  => Http::response('IP نامعتبر است.', 200, ['Content-Type' => 'text/plain']),
    ]);

    $expected = __('payment_gateways.acecr_legacy.errors.initiation_invalid', [
        'detail' => ': IP نامعتبر است.',
    ]);

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment))
        ->toThrow(PaymentGatewayRejectedException::class, $expected);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($payment->transactions()->sole()->error_message)->toContain('IP نامعتبر است.');
});

it('verifies and settles successful callbacks through the provider confirmation endpoints', function (): void {
    $payment = acecrLegacyPayment();
    app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789')
        ->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake([
        'https://acecr.test/Mellat/VerifyRequest' => Http::response('"0"'),
        'https://acecr.test/Mellat/SettleRequest' => Http::response('"0"'),
    ]);
    Event::fake([PaymentCompletedEvent::class]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    $expected = [
        'SaleOrderId'     => '1234567890123456789',
        'SaleReferenceId' => 'SALE-456',
        'ResCode'         => '0',
    ];
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acecr.test/Mellat/VerifyRequest' && $request->data() === $expected);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acecr.test/Mellat/SettleRequest' && $request->data() === $expected);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::COMPLETED)
        ->and($payment->fresh()->last_gateway_reference)->toBe('SALE-456')
        ->and($payment->transactions()->sole()->status)->toBe(PaymentTransactionStatusEnum::COMPLETED);
    Event::assertDispatchedOnce(PaymentCompletedEvent::class);
});

it('treats already verified and already settled codes as success', function (string $code): void {
    $payment = acecrLegacyPayment();
    app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789')
        ->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake([
        'https://acecr.test/Mellat/VerifyRequest' => Http::response('"'.$code.'"'),
        'https://acecr.test/Mellat/SettleRequest' => Http::response('"'.$code.'"'),
    ]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::COMPLETED)
        ->and($payment->transactions()->sole()->status)->toBe(PaymentTransactionStatusEnum::COMPLETED);
})->with(['already verified' => ['43'], 'already settled' => ['45']]);

it('completes a callback that omits RefId', function (): void {
    $payment = acecrLegacyPayment();
    app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789')
        ->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake([
        'https://acecr.test/Mellat/VerifyRequest' => Http::response('"0"'),
        'https://acecr.test/Mellat/SettleRequest' => Http::response('"0"'),
    ]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment, null));

    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::COMPLETED);
});

it('fails a payment and skips settlement when provider verification returns a failure code', function (): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789');
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake(['https://acecr.test/Mellat/VerifyRequest' => Http::response('"42"')]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    Http::assertSentCount(1);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($transaction->fresh()->status)->toBe(PaymentTransactionStatusEnum::FAILED)
        ->and($transaction->fresh()->error_code)->toBe('verification_failed')
        ->and($transaction->fresh()->error_message)->toContain('42');
});

it('fails a payment when the provider refuses settlement', function (): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789');
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake([
        'https://acecr.test/Mellat/VerifyRequest' => Http::response('"0"'),
        'https://acecr.test/Mellat/SettleRequest' => Http::response('"42"'),
    ]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($transaction->fresh()->status)->toBe(PaymentTransactionStatusEnum::FAILED)
        ->and($transaction->fresh()->error_code)->toBe('settlement_failed')
        ->and($transaction->fresh()->error_message)->toContain('42');
});

it('leaves payment pending when confirmation response is ambiguous', function (int $status, string $body): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789');
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake(['https://acecr.test/Mellat/VerifyRequest' => Http::response($body, $status)]);

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment)))
        ->toThrow(RuntimeException::class);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::PENDING)
        ->and($transaction->fresh()->status)->toBe(PaymentTransactionStatusEnum::INITIATED);
})->with([
    'upstream failure'   => [503, 'unavailable'],
    'malformed response' => [200, 'not-a-code'],
]);

it('rejects callbacks whose RefId does not match the stored payment attempt', function (): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment, '1234567890123456789');
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake();

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment, 'REF-TAMPERED')))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});
