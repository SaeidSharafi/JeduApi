<?php

declare(strict_types=1);

use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentPurposeEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Events\OrderStatusUpdatedEvent;
use App\Events\PaymentCompletedEvent;
use App\Models\NotificationDelivery;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'sms.gateways.ippanel.enabled'                    => true,
        'sms.gateways.ippanel.api_key'                    => 'test-key',
        'sms.gateways.ippanel.from'                       => '1000',
        'sms.gateways.ippanel.sandbox'                    => false,
        'sms.notifications.order_paid.enabled'            => true,
        'sms.notifications.order_paid.pattern_code'       => 'pay-pattern',
        'sms.notifications.order_completed.enabled'       => true,
        'sms.notifications.order_completed.pattern_code'  => 'complete-pattern',
        'sms.notifications.order_registered.enabled'      => true,
        'sms.notifications.order_registered.pattern_code' => 'registered-pattern',
    ]);

    Http::fake(['api2.ippanel.com/*' => Http::response(['data' => ['message_id' => 'm-1']], 200)]);
});

function notificationPaidOrder(PaymentMethodEnum $method = PaymentMethodEnum::MELLAT_GATEWAY, int $amount = 250_000): array
{
    $user    = User::factory()->create(['phone' => fake()->unique()->numerify('0912#######')]);
    $order   = Order::factory()->create(['customer_id' => $user->id, 'status' => OrderStatusEnum::PENDING]);
    $payment = Payment::factory()->create([
        'order_id'    => $order->id,
        'customer_id' => $user->id,
        'purpose'     => PaymentPurposeEnum::ORDER,
        'method'      => $method,
        'amount'      => $amount,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);

    return [$user, $order, $payment];
}

it('notifies the customer of an online payment and dedupes a replay', function (): void {
    [$user, $order, $payment] = notificationPaidOrder();

    PaymentCompletedEvent::dispatch($payment);
    PaymentCompletedEvent::dispatch($payment);

    Http::assertSent(fn ($request): bool => $request->data()['variable']['name'] === $user->full_name);

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::PAYMENT_RECEIVED->value)
        ->and(SmsLog::query()->where('type', 'ORDER')->count())->toBe(1)
        ->and(NotificationDelivery::query()->where('type', 'payment_received')->where('channel', 'sms')->first()?->status)->toBe('sent');
});

it('texts the customer when a free order needs no payment', function (): void {
    [$user, , $payment] = notificationPaidOrder(PaymentMethodEnum::NO_PAYMENT, 0);

    PaymentCompletedEvent::dispatch($payment);
    PaymentCompletedEvent::dispatch($payment);

    expect($user->notifications()->count())->toBe(0)
        ->and(SmsLog::query()->where('type', 'ORDER_REGISTERED')->count())->toBe(1)
        ->and(SmsLog::query()->where('type', 'ORDER')->count())->toBe(0)
        ->and(NotificationDelivery::query()->where('type', 'order_registered')->where('channel', 'sms')->first()?->status)->toBe('sent');
});

it('leaves a bank transfer without the registered-order sms', function (): void {
    [$user, , $payment] = notificationPaidOrder(PaymentMethodEnum::BANK_TRANSFER, 250_000);

    PaymentCompletedEvent::dispatch($payment);

    expect($user->notifications()->count())->toBe(0)
        ->and(SmsLog::count())->toBe(0);
});

it('notifies the customer when the order completes, once per order', function (): void {
    [$user, $order] = notificationPaidOrder();

    $order->update(['status' => OrderStatusEnum::COMPLETED]);

    OrderStatusUpdatedEvent::dispatch($order->fresh());
    OrderStatusUpdatedEvent::dispatch($order->fresh());

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::ORDER_COMPLETED->value)
        ->and(SmsLog::query()->where('type', 'ORDER_COMPLETED')->count())->toBe(1);
});

it('records a failed payment in-app only', function (): void {
    [$user, $order, $payment] = notificationPaidOrder();

    PaymentTransaction::factory()->create([
        'payment_id'   => $payment->id,
        'status'       => PaymentTransactionStatusEnum::FAILED,
        'error_code'   => 'RESULT_CODE_17',
        'completed_at' => now(),
    ]);

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::PAYMENT_FAILED->value)
        ->and(SmsLog::count())->toBe(0);
});

it('notifies the customer when a refund is opened', function (): void {
    [$user, $order] = notificationPaidOrder();

    Refund::factory()->create([
        'order_id' => $order->id,
        'amount'   => 100_000,
        'status'   => 'pending',
    ]);

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::REFUND_REQUESTED->value);
});
