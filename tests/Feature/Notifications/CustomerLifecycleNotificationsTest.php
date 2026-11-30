<?php

declare(strict_types=1);

use App\Enums\EnrollmentStatusEnum;
use App\Enums\Notification\CustomerNotificationTypeEnum;
use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Events\OrderPlacedEvent;
use App\Events\OrderStatusUpdatedEvent;
use App\Events\Wallet\WalletToppedUpEvent;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'sms.gateways.ippanel.enabled'                    => true,
        'sms.gateways.ippanel.api_key'                    => 'test-key',
        'sms.gateways.ippanel.from'                       => '1000',
        'sms.gateways.ippanel.sandbox'                    => false,
        'sms.notifications.enrollment_ready.enabled'      => true,
        'sms.notifications.enrollment_ready.pattern_code' => 'access-pattern',
        'sms.notifications.wallet_topup.enabled'          => true,
        'sms.notifications.wallet_topup.pattern_code'     => 'topup-pattern',
    ]);

    Http::fake(['api2.ippanel.com/*' => Http::response(['data' => ['message_id' => 'm-1']], 200)]);
});

function notificationCustomerOrder(): array
{
    $user  = User::factory()->create(['phone' => '09123456789']);
    $order = Order::factory()->create(['customer_id' => $user->id]);

    return [$user, $order];
}

it('records an in-app order-placed notification', function (): void {
    [$user, $order] = notificationCustomerOrder();

    OrderPlacedEvent::dispatch($order);

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::ORDER_PLACED->value);
});

it('notifies ready access in-app and once per order by sms', function (): void {
    [$user, $order] = notificationCustomerOrder();

    $first = Enrollment::factory()->create([
        'order_id'            => $order->id,
        'customer_id'         => $user->id,
        'enrollment_status'   => EnrollmentStatusEnum::ACTIVE,
        'provisioning_status' => ProvisioningStatusEnum::IN_PROGRESS,
    ]);
    $second = Enrollment::factory()->create([
        'order_id'            => $order->id,
        'customer_id'         => $user->id,
        'enrollment_status'   => EnrollmentStatusEnum::ACTIVE,
        'provisioning_status' => ProvisioningStatusEnum::IN_PROGRESS,
    ]);

    $first->update(['provisioning_status' => ProvisioningStatusEnum::DEGRADED]);
    $second->update(['provisioning_status' => ProvisioningStatusEnum::DEGRADED]);

    $first->update(['provisioning_status' => ProvisioningStatusEnum::HEALTHY]);
    $second->update(['provisioning_status' => ProvisioningStatusEnum::HEALTHY]);

    expect($user->notifications()->count())->toBe(2)
        ->and(SmsLog::query()->where('type', 'ENROLLMENT')->count())->toBe(1);
});

it('notifies a wallet top-up in-app and by sms', function (): void {
    [$user, $order] = notificationCustomerOrder();

    $payment = Payment::factory()->create([
        'order_id'    => null,
        'customer_id' => $user->id,
        'amount'      => 500_000,
        'purpose'     => 'wallet_topup',
        'status'      => 'completed',
    ]);

    WalletToppedUpEvent::dispatch($payment);

    expect($user->notifications()->count())->toBe(1)
        ->and(SmsLog::query()->where('type', 'WALLET_TOPUP')->count())->toBe(1);
});

it('notifies a shop-side cancellation once', function (): void {
    [$user, $order] = notificationCustomerOrder();

    $order->update([
        'status'           => OrderStatusEnum::CANCELLED,
        'cancelled_reason' => OrderCancellationReasonEnum::SYSTEM,
    ]);

    OrderStatusUpdatedEvent::dispatch($order->fresh());
    OrderStatusUpdatedEvent::dispatch($order->fresh());

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['type'])->toBe(CustomerNotificationTypeEnum::ORDER_CANCELLED->value);
});

it('warns before access ends, once per window', function (): void {
    [$user, $order] = notificationCustomerOrder();

    Enrollment::factory()->create([
        'order_id'          => $order->id,
        'customer_id'       => $user->id,
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_end_date'   => now()->addDays(30)->toDateString(),
    ]);

    $this->artisan('enrollments:notify-expiring')->assertSuccessful();
    $this->artisan('enrollments:notify-expiring')->assertSuccessful();

    expect($user->notifications()->count())->toBe(1);
});
