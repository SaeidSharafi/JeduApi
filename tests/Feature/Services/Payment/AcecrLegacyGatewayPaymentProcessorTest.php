<?php

declare(strict_types=1);

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Enums\System\SettingKeyEnum;
use App\Events\PaymentCompletedEvent;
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
        'additional_data' => 'qazvin.jdereg.ir',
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

function acecrLegacyCallback(Payment $payment, string $refId = 'REF-123'): array
{
    $transaction = $payment->transactions()->first();

    return [
        'SaleOrderId'     => $transaction->transaction_reference,
        'SaleReferenceId' => 'SALE-456',
        'ResCode'         => '0',
        'RefId'           => $refId,
    ];
}

it('initiates payment and stores the RefId without executing returned HTML', function (): void {
    $payment = acecrLegacyPayment();
    Http::fake(['https://acecr.test/Mellat/ProceedPayment' => Http::response(
        "<script>postRefId('REF-123','https://bpm.shaparak.ir/pgwchannel/startpay.mellat');</script>",
        200,
        ['Content-Type' => 'text/html'],
    )]);

    $result      = app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment);
    $transaction = $payment->transactions()->sole();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url()                                             === 'https://acecr.test/Mellat/ProceedPayment'
        && $request->data()                                            === [
            'returnurl'      => route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]),
            'description'    => 'Payment '.$transaction->transaction_reference,
            'price'          => 10000,
            'orderId'        => $transaction->transaction_reference,
            'additionaldata' => 'qazvin.jdereg.ir',
            'MerchantID'     => 'Integrated:1510009600101161',
        ]);
    expect($result->redirect_method)->toBe('POST')
        ->and($result->redirect_url)->toBe('https://bpm.shaparak.ir/pgwchannel/startpay.mellat')
        ->and($result->redirect_data)->toBe(['RefId' => 'REF-123'])
        ->and($transaction->gateway_response)->toBe(['RefId' => 'REF-123'])
        ->and($payment->fresh()->status)->toBe(PaymentStatusEnum::PENDING);
});

it('surfaces the provider rejection body when initiation fails', function (): void {
    $payment   = acecrLegacyPayment();
    $rejection = '"دامنه بازگشت برای پرداخت واقعی فعال نیست"';

    Http::fake(['https://acecr.test/Mellat/ProceedPayment' => Http::response($rejection, 400)]);

    $expected = __('payment_gateways.acecr_legacy.errors.initiation_failed', [
        'status' => 400,
        'detail' => ': '.$rejection,
    ]);

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment))
        ->toThrow(RuntimeException::class, $expected);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($payment->transactions()->sole()->error_message)
        ->toContain($rejection);
});

it('uses the Qazvin center for previously saved configs without additional data', function (): void {
    app(SettingsService::class)->set(SettingKeyEnum::ACECR_LEGACY, [
        'config' => ['terminal_id' => '1510009600101161'],
    ]);

    $payment = acecrLegacyPayment();
    Http::fake(['https://acecr.test/Mellat/ProceedPayment' => Http::response(
        "<script>postRefId('REF-123','https://bpm.shaparak.ir/pgwchannel/startpay.mellat');</script>",
        200,
    )]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment);

    Http::assertSent(fn (Request $request): bool => $request->data()['additionaldata'] === 'qazvin.jdereg.ir');
});

it('uses the configured center routing value while retaining the merchant ID', function (): void {
    app(SettingsService::class)->set(SettingKeyEnum::ACECR_LEGACY, [
        'config' => [
            'terminal_id'     => '1510009600101161',
            'additional_data' => 'tehran.jdereg.ir',
        ],
    ]);

    $payment = acecrLegacyPayment();
    Http::fake(['https://acecr.test/Mellat/ProceedPayment' => Http::response(
        "<script>postRefId('REF-123','https://bpm.shaparak.ir/pgwchannel/startpay.mellat');</script>",
        200,
    )]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->process($payment);

    Http::assertSent(fn (Request $request): bool => $request->data()['additionaldata'] === 'tehran.jdereg.ir'
        && $request->data()['MerchantID']                                              === 'Integrated:1510009600101161');
});

it('verifies and settles successful callbacks sequentially using the documented fields', function (): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake([
        'https://acecr.test/Mellat/VerifyRequest' => Http::response('"43"'),
        'https://acecr.test/Mellat/SettleRequest' => Http::response('"45"'),
    ]);
    Event::fake([PaymentCompletedEvent::class]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    $expected = [
        'SaleOrderId'     => $transaction->transaction_reference,
        'SaleReferenceId' => 'SALE-456',
        'ResCode'         => '0',
    ];
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acecr.test/Mellat/VerifyRequest' && $request->data() === $expected);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acecr.test/Mellat/SettleRequest' && $request->data() === $expected);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::COMPLETED)
        ->and($payment->fresh()->last_gateway_reference)->toBe('SALE-456')
        ->and($transaction->fresh()->status)->toBe(PaymentTransactionStatusEnum::COMPLETED);
    Event::assertDispatchedOnce(PaymentCompletedEvent::class);
});

it('fails a payment and skips settlement when provider verification fails', function (): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake(['https://acecr.test/Mellat/VerifyRequest' => Http::response('17')]);

    app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment));

    Http::assertSentCount(1);
    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($transaction->fresh()->status)->toBe(PaymentTransactionStatusEnum::FAILED)
        ->and($transaction->fresh()->error_code)->toBe('verification_failed');
});

it('leaves payment pending when confirmation response is ambiguous', function (int $status, string $body): void {
    $payment     = acecrLegacyPayment();
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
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
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
    $transaction->update(['gateway_response' => ['RefId' => 'REF-123']]);
    Http::fake();

    expect(fn () => app(AcecrLegacyGatewayPaymentProcessor::class)->verify($payment, acecrLegacyCallback($payment, 'REF-TAMPERED')))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});
