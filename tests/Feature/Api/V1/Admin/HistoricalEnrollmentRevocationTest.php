<?php

declare(strict_types=1);

use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Provisioning\RevokeEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProvisioningAttempt;
use App\Models\User;
use App\Services\Provisioning\EnrollmentRevocationService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Traits\AuthTestTrait;

uses(AuthTestTrait::class);

mutates(EnrollmentRevocationService::class);

it('suspends a historical course locally and allows staff to confirm revocation without provider jobs', function (): void {
    Queue::fake();
    $customer = User::factory()->create();
    $order    = Order::factory()->create([
        'customer_id'            => $customer->id,
        'customer_email'         => $customer->email,
        'customer_phone'         => $customer->phone,
        'customer_first_name'    => $customer->first_name,
        'customer_last_name'     => $customer->last_name,
        'customer_snapshot_json' => $customer->toArray(),
    ]);
    $item = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => 'Legacy Revocation Course',
        'sku'                        => 'legacy-revoke-1',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'              => 'Legacy Revocation Course',
            'short_name'        => 'Legacy revoke',
            'delivery_method'   => 'lms_moodle',
            'fulfillment_type'  => 'online_service',
            'price'             => 1000,
            'details_json'      => ['moodle_course_id' => 123],
            'legacy_product_id' => 1,
            'uuid'              => 'legacy-revoke-course-1',
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $customer->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_data'          => ['providers' => [
            'moodle' => [
                'status' => 'success',
                'data'   => ['moodle_user_id' => 9, 'moodle_course_id' => 123],
            ],
            'ims' => [
                'status' => 'failed',
                'data'   => ['ims_enrollment_id' => 987],
            ],
        ]],
    ]);

    expect(app(EnrollmentRevocationService::class)->begin($enrollment))->toBe([])
        ->and($enrollment->fresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::SUSPENDED);
    expect(app(EnrollmentRevocationService::class)->begin($enrollment))->toBe([])
        ->and($enrollment->fresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::MANUAL_ACTION_REQUIRED);
    Queue::assertNotPushed(RevokeEnrollmentProviderJob::class);

    $this->authorized_user([PermissionEnum::ENROLLMENT_WAIVE_PROVISION->value]);
    $this->postJson(route('api.v1.admin.enrollments.confirm-revocation', ['enrollment' => $enrollment->id]), [
        'reason' => 'Removed manually from the legacy provider.',
    ])
        ->assertOk()
        ->assertJsonPath('data.revocation_status.value', EnrollmentRevocationStatusEnum::REVOKED->value)
        ->assertJsonPath('data.enrollment_status.value', EnrollmentStatusEnum::CANCELLED->value);

    expect($enrollment->fresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::REVOKED)
        ->and($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::CANCELLED);
    expect(ProvisioningAttempt::query()
        ->where('enrollment_id', $enrollment->id)
        ->where('provider', ProvisioningProviderEnum::MOODLE->value)
        ->where('trigger', ProvisioningTriggerEnum::REVOCATION->value)
        ->where('status', ProvisioningAttemptStatusEnum::SUCCEEDED->value)
        ->where('staff_id', auth('staff')->id())
        ->whereJsonContains('failure_metadata->reason', 'Removed manually from the legacy provider.')
        ->exists())->toBeTrue()
        ->and(ProvisioningAttempt::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('provider', ProvisioningProviderEnum::IMS->value)
            ->where('trigger', ProvisioningTriggerEnum::REVOCATION->value)
            ->where('status', ProvisioningAttemptStatusEnum::SUCCEEDED->value)
            ->where('staff_id', auth('staff')->id())
            ->exists())->toBeTrue();
    Queue::assertNotPushed(RevokeEnrollmentProviderJob::class);
});

it('locally cancels a historical enrollment when no external provider grant is recorded', function (): void {
    Queue::fake();
    $customer = User::factory()->create();
    $order    = Order::factory()->create([
        'customer_id'            => $customer->id,
        'customer_email'         => $customer->email,
        'customer_phone'         => $customer->phone,
        'customer_first_name'    => $customer->first_name,
        'customer_last_name'     => $customer->last_name,
        'customer_snapshot_json' => $customer->toArray(),
    ]);
    $item = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => 'Legacy In-Person Course',
        'sku'                        => 'legacy-revoke-no-provider',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'              => 'Legacy In-Person Course',
            'short_name'        => 'Legacy in person',
            'delivery_method'   => 'in_person',
            'fulfillment_type'  => 'in_person_service',
            'price'             => 1000,
            'details_json'      => [],
            'legacy_product_id' => 2,
            'uuid'              => 'legacy-revoke-course-2',
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $customer->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_data'          => [],
    ]);

    expect(app(EnrollmentRevocationService::class)->begin($enrollment))->toBe([])
        ->and($enrollment->fresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::REVOKED)
        ->and($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::CANCELLED)
        ->and(app(EnrollmentRevocationService::class)->begin($enrollment))->toBe([]);
    Queue::assertNotPushed(RevokeEnrollmentProviderJob::class);
    $this->assertDatabaseCount('provisioning_attempts', 0);

    $enrollment->forceFill([
        'revocation_status' => EnrollmentRevocationStatusEnum::MANUAL_ACTION_REQUIRED,
        'enrollment_status' => EnrollmentStatusEnum::SUSPENDED,
    ])->saveQuietly();
    $this->authorized_user([PermissionEnum::ENROLLMENT_WAIVE_PROVISION->value]);
    $this->postJson(route('api.v1.admin.enrollments.confirm-revocation', ['enrollment' => $enrollment->id]), [
        'reason' => 'No external grant was recorded.',
    ])
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __('messages.provisioning.revocation_not_supported')]);
    Queue::assertNotPushed(RevokeEnrollmentProviderJob::class);
});
