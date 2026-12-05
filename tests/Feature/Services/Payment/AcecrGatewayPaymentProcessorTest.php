<?php

declare(strict_types=1);

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentPurposeEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Enums\System\SettingKeyEnum;
use App\Events\PaymentCompletedEvent;
use App\Models\Payment;
use App\Services\Payment\AcecrGatewayPaymentProcessor;
use App\Services\Payment\PaymentProcessorFactory;
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

mutates(AcecrGatewayPaymentProcessor::class);

beforeEach(function (): void {
    config(['payments.acecr_rest' => [
        'api_url'        => 'https://acecr.test/api/v1',
        'api_key'        => 'test-key',
        'api_secret'     => 'test-signing-secret',
        'webhook_secret' => 'test-callback-secret',
    ]]);
    URL::forceScheme('https');
    $this->freezeTime();
});

it('signs the exact JSON body and redirects to the hosted ACECR payment', function (): void {
    $payment    = Payment::factory()->create(['method' => PaymentMethodEnum::ACECR_GATEWAY, 'amount' => 10000, 'status' => PaymentStatusEnum::PENDING]);
    $providerId = '83fadbd2-2f51-4fe4-8ef4-349e4d735181';
    app(SettingsService::class)->set(SettingKeyEnum::ACECR, ['config' => [
        'api_key'    => 'saved-key',
        'api_secret' => 'saved-signing-secret',
        'gateway'    => 'sandbox',
    ]]);
    Http::preventStrayRequests();
    Http::fake(['https://acecr.test/api/v1/payments' => fn (Request $request) => Http::response([
        'paymentId'   => $providerId,
        'orderId'     => $request->data()['orderId'],
        'amount'      => 10000,
        'status'      => 'pending',
        'redirectUrl' => 'https://acecr.test/pay/Ab_C-123',
    ], 201)]);

    $result      = app(PaymentProcessorFactory::class)->make($payment->method)->process($payment);
    $transaction = $payment->transactions()->sole();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->data() === [
        'orderId'     => $transaction->transaction_reference,
        'amount'      => 10000,
        'callbackUrl' => route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]),
        'gateway'     => 'sandbox',
    ] && $request->hasHeader('X-Api-Key', 'saved-key')
        && $request->hasHeader('X-Timestamp', (string) now()->timestamp)
        && $request->hasHeader('X-Signature', hash_hmac('sha256', now()->timestamp.'.'.$request->body(), 'saved-signing-secret'))
        && $request->hasHeader('Idempotency-Key', $transaction->transaction_reference));
    expect($result->redirect_method)->toBe('GET')
        ->and($result->redirect_url)->toBe('https://acecr.test/pay/Ab_C-123')
        ->and($transaction->gateway_response)->toBe(['paymentId' => $providerId]);
});

it('does not redirect to another host when ACECR returns an unexpected destination', function (): void {
    $payment = Payment::factory()->create(['method' => PaymentMethodEnum::ACECR_GATEWAY, 'status' => PaymentStatusEnum::PENDING]);
    Http::preventStrayRequests();
    Http::fake(['https://acecr.test/api/v1/payments' => fn (Request $request) => Http::response([
        'paymentId'   => '83fadbd2-2f51-4fe4-8ef4-349e4d735181',
        'orderId'     => $request->data()['orderId'],
        'amount'      => $payment->amount,
        'redirectUrl' => 'https://other.test/pay/Ab_C-123',
    ], 201)]);

    expect(fn () => app(PaymentProcessorFactory::class)->make($payment->method)->process($payment))
        ->toThrow(RuntimeException::class, 'ACECR returned invalid payment creation data.');
    expect($payment->refresh()->status)->toBe(PaymentStatusEnum::PENDING);
    Http::assertSentCount(1);
});

it('uses a signed status inquiry as the source of truth for browser callbacks', function (string $remoteStatus, string $condition, PaymentStatusEnum $status, int $calls): void {
    $payment = Payment::factory()->create([
        'method'   => PaymentMethodEnum::ACECR_GATEWAY,
        'purpose'  => PaymentPurposeEnum::WALLET_TOPUP,
        'order_id' => null,
        'amount'   => 10000,
        'status'   => PaymentStatusEnum::PENDING,
    ]);
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
    $providerId  = '83fadbd2-2f51-4fe4-8ef4-349e4d735181';
    $transaction->update(['gateway_response' => ['paymentId' => $providerId]]);
    Event::fake([PaymentCompletedEvent::class]);
    Http::preventStrayRequests();
    $endpoint = 'https://acecr.test/api/v1/payments/'.$providerId;
    Http::fake([$endpoint => Http::response([
        'paymentId'   => $providerId,
        'orderId'     => $transaction->transaction_reference,
        'amount'      => $condition === 'remote amount mismatch' ? 9999 : 10000,
        'status'      => $remoteStatus,
        'referenceId' => '1234567',
    ])]);
    $fields = [
        'amount'    => '10000',
        'message'   => 'Paid & confirmed',
        'orderId'   => $transaction->transaction_reference,
        'paymentId' => $providerId,
        'status'    => 'paid',
        'ts'        => (string) (now()->timestamp - ($condition === 'stale' ? 301 : 0)),
    ];
    $fields['signature'] = hash_hmac('sha256', $fields['ts'].'.'.urldecode(http_build_query($fields)), 'test-callback-secret');
    if ($condition === 'tampered') {
        $fields['message'] = 'Changed';
    }
    $callback = route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]);

    if ($condition === 'post') {
        $this->post($callback, $fields)->assertRedirect();
    } else {
        $this->get($callback.'?'.http_build_query($fields))->assertRedirect();
    }

    expect($payment->refresh()->status)->toBe($status)
        ->and($transaction->refresh()->status)->toBe(match ($status) {
            PaymentStatusEnum::COMPLETED => PaymentTransactionStatusEnum::COMPLETED,
            PaymentStatusEnum::FAILED    => PaymentTransactionStatusEnum::FAILED,
            default                      => PaymentTransactionStatusEnum::INITIATED,
        });
    Http::assertSentCount($calls);
    if ($calls > 0) {
        Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint && $request->method() === 'GET' && $request->body() === ''
                                                                                      && $request->hasHeader('X-Signature', hash_hmac('sha256', now()->timestamp.'.', 'test-signing-secret')));
    }
    if ($status === PaymentStatusEnum::COMPLETED) {
        expect($payment->last_gateway_reference)->toBe('1234567');
        $this->get($callback.'?'.http_build_query($fields))->assertRedirect();
        Http::assertSentCount(1);
        Event::assertDispatchedOnce(PaymentCompletedEvent::class);
    } else {
        Event::assertNotDispatched(PaymentCompletedEvent::class);
    }
})->with([
    'paid GET'                            => ['paid', 'get', PaymentStatusEnum::COMPLETED, 1],
    'paid POST'                           => ['paid', 'post', PaymentStatusEnum::COMPLETED, 1],
    'pending despite browser paid claim'  => ['pending', 'get', PaymentStatusEnum::PENDING, 1],
    'canceled despite browser paid claim' => ['canceled', 'get', PaymentStatusEnum::FAILED, 1],
    'wrong authoritative amount'          => ['paid', 'remote amount mismatch', PaymentStatusEnum::PENDING, 1],
    'tampered callback'                   => ['paid', 'tampered', PaymentStatusEnum::PENDING, 0],
    'expired signature'                   => ['paid', 'stale', PaymentStatusEnum::PENDING, 0],
]);

it('surfaces the provider error code when payment creation is refused', function (): void {
    $payment = Payment::factory()->create(['method' => PaymentMethodEnum::ACECR_GATEWAY, 'amount' => 10000, 'status' => PaymentStatusEnum::PENDING]);
    Http::preventStrayRequests();
    Http::fake(['https://acecr.test/api/v1/payments' => Http::response([
        'error' => ['code' => 'GATEWAY_NOT_AVAILABLE', 'message' => 'درگاه برای این دامنه فعال نیست'],
    ], 422)]);

    expect(fn () => app(PaymentProcessorFactory::class)->make($payment->method)->process($payment))
        ->toThrow(RuntimeException::class, __('payment_gateways.acecr.errors.creation_failed', [
            'status' => 422,
            'detail' => ': GATEWAY_NOT_AVAILABLE: درگاه برای این دامنه فعال نیست',
        ]));
    expect($payment->refresh()->status)->toBe(PaymentStatusEnum::FAILED)
        ->and($payment->transactions()->sole()->error_message)
        ->toBe('GATEWAY_NOT_AVAILABLE: درگاه برای این دامنه فعال نیست');
});

it('retries a dropped connection with the same idempotency key', function (): void {
    $payment = Payment::factory()->create(['method' => PaymentMethodEnum::ACECR_GATEWAY, 'amount' => 10000, 'status' => PaymentStatusEnum::PENDING]);
    $calls   = 0;
    Http::preventStrayRequests();
    Http::fake(['https://acecr.test/api/v1/payments' => function (Request $request) use (&$calls) {
        $calls++;

        if ($calls === 1) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response([
            'paymentId'   => '83fadbd2-2f51-4fe4-8ef4-349e4d735181',
            'orderId'     => $request->data()['orderId'],
            'amount'      => 10000,
            'status'      => 'pending',
            'redirectUrl' => 'https://acecr.test/pay/Ab_C-123',
        ], 201);
    }]);

    $result      = app(PaymentProcessorFactory::class)->make($payment->method)->process($payment);
    $transaction = $payment->transactions()->sole();

    expect($calls)->toBe(2)
        ->and($result->redirect_url)->toBe('https://acecr.test/pay/Ab_C-123')
        ->and($transaction->gateway_response)->toBe(['paymentId' => '83fadbd2-2f51-4fe4-8ef4-349e4d735181']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', $transaction->transaction_reference));
});

it('leaves the payment pending when the provider reports a post-payment status', function (): void {
    $payment = Payment::factory()->create([
        'method'   => PaymentMethodEnum::ACECR_GATEWAY,
        'purpose'  => PaymentPurposeEnum::WALLET_TOPUP,
        'order_id' => null,
        'amount'   => 10000,
        'status'   => PaymentStatusEnum::PENDING,
    ]);
    $transaction = app(PaymentTransactionReferenceService::class)->generateFor($payment);
    $providerId  = '83fadbd2-2f51-4fe4-8ef4-349e4d735181';
    $transaction->update(['gateway_response' => ['paymentId' => $providerId]]);
    Http::preventStrayRequests();
    Http::fake(['https://acecr.test/api/v1/payments/'.$providerId => Http::response([
        'paymentId'   => $providerId,
        'orderId'     => $transaction->transaction_reference,
        'amount'      => 10000,
        'status'      => 'refunded',
        'referenceId' => '1234567',
    ])]);
    $fields = [
        'amount'    => '10000',
        'message'   => 'Refunded',
        'orderId'   => $transaction->transaction_reference,
        'paymentId' => $providerId,
        'status'    => 'paid',
        'ts'        => (string) now()->timestamp,
    ];
    $fields['signature'] = hash_hmac('sha256', $fields['ts'].'.'.urldecode(http_build_query($fields)), 'test-callback-secret');
    $callback            = route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]);

    $this->get($callback.'?'.http_build_query($fields))->assertRedirect();

    expect($payment->refresh()->status)->toBe(PaymentStatusEnum::PENDING)
        ->and($transaction->refresh()->status)->toBe(PaymentTransactionStatusEnum::INITIATED)
        ->and($transaction->refresh()->error_code)->toBe('refunded');
});
