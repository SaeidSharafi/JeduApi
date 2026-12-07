<?php

declare(strict_types=1);

use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Exceptions\Gateway\PaymentGatewayConfigurationException;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\DigipayPaymentProcessor;
use Illuminate\Support\Facades\Cache;

mutates(DigipayPaymentProcessor::class);

it('marks a missing Digipay configuration as a definitive failed payment', function (): void {
    config()->set('payments.digipay.config.client_id', null);
    Cache::flush();

    $user    = User::factory()->create();
    $payment = Payment::factory()->create([
        'customer_id' => $user->id,
        'method'      => PaymentMethodEnum::DIGIPAY,
        'status'      => PaymentStatusEnum::PENDING,
    ]);

    expect(fn () => app(DigipayPaymentProcessor::class)->process($payment))
        ->toThrow(PaymentGatewayConfigurationException::class);

    expect($payment->fresh()->status)->toBe(PaymentStatusEnum::FAILED);

    $transaction = $payment->transactions()->sole();
    expect($transaction->status)->toBe(PaymentTransactionStatusEnum::FAILED)
        ->and($transaction->error_code)->toBe('GATEWAY_NOT_CONFIGURED');
});
