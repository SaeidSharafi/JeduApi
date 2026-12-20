<?php

declare(strict_types=1);

use App\Actions\Admin\Enrollment\ManualProvisioningRecoveryAction;
use App\Data\Admin\Enrollment\ManualProvisioningResolutionData;
use App\Data\Admin\Enrollment\ManualProvisioningWaiverData;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductDeliveryOption;
use App\Models\ProvisioningAttempt;
use App\Models\Staff;
use Illuminate\Validation\ValidationException;

mutates(ManualProvisioningRecoveryAction::class);

it('records a staff-attributed manual provider resolution', function (): void {
    $enrollment = Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
    $enrollment->update([
        'provisioning_plan' => ['version' => 1, 'providers' => [['provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready']], 'status' => 'manual_action_required'],
        'provisioning_data' => ['providers' => ['skyroom' => ['status' => 'manual_action_required']]],
    ]);
    $staff = Staff::factory()->create();

    $result = app(ManualProvisioningRecoveryAction::class)->resolve(
        $enrollment,
        new ManualProvisioningResolutionData(ProvisioningProviderEnum::SKYROOM, ['room_id' => 42], 'Room was verified by support.'),
        $staff->id,
    );

    expect($result->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(ProvisioningAttempt::query()->where('staff_id', $staff->id)->where('provider', 'skyroom')->exists())->toBeTrue();
});

it('stamps manual references with the server time instead of the submitted timestamp', function (ProvisioningProviderEnum $provider, array $references): void {
    $this->freezeTime();
    $enrollment = Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
    $enrollment->updateQuietly(['provisioning_plan' => ['version' => 1, 'providers' => [[
        'provider' => $provider->value, 'applicable' => true, 'readiness' => 'ready',
    ]], 'status' => 'manual_action_required']]);

    $result = app(ManualProvisioningRecoveryAction::class)->resolve(
        $enrollment,
        new ManualProvisioningResolutionData($provider, $references, 'Verified by staff'),
        Staff::factory()->create()->id,
    );

    expect(data_get($result->provisioning_data, "providers.{$provider->value}.data.provisioned_at"))
        ->toBe(now()->toISOString());
})->with([
    'Moodle with a supplied value' => [ProvisioningProviderEnum::MOODLE, [
        'moodle_user_id' => 1, 'moodle_course_id' => 2, 'moodle_username' => 'nc0012345678', 'provisioned_at' => 'not a date',
    ]],
    'IMS without a supplied value' => [ProvisioningProviderEnum::IMS, [
        'ims_student_id' => 1, 'ims_enrollment_id' => 2, 'course_code' => 'C-1',
    ]],
    'Eight with a structured supplied value' => [ProvisioningProviderEnum::LMS_EIGHT, [
        'lms_username' => 'nc0012345678', 'lms_course_id' => 2, 'provisioned_at' => ['unexpected'],
    ]],
]);

it('waives a provider and activates only after all requirements are resolved', function (): void {
    $enrollment = Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
    $enrollment->update([
        'provisioning_plan' => ['version' => 1, 'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']], 'status' => 'manual_action_required'],
        'provisioning_data' => ['providers' => ['moodle' => ['status' => 'manual_action_required']]],
    ]);

    $result = app(ManualProvisioningRecoveryAction::class)->waive(
        $enrollment,
        new ManualProvisioningWaiverData(ProvisioningProviderEnum::MOODLE, 'Customer received access through an approved exception.'),
        Staff::factory()->create()->id,
    );

    expect($result->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and($result->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY);
});

it('rejects references for a provider outside the canonical plan', function (): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->update(['provisioning_plan' => ['version' => 1, 'providers' => [], 'status' => 'healthy']]);

    expect(fn () => app(ManualProvisioningRecoveryAction::class)->resolve(
        $enrollment,
        new ManualProvisioningResolutionData(ProvisioningProviderEnum::SKYROOM, ['room_id' => 42], 'Verified.'),
        Staff::factory()->create()->id,
    ))->toThrow(ValidationException::class);
});

it('previews and archives a replaced provisioning plan with staff attribution', function (): void {
    $this->freezeTime();
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::DIRECT_DOWNLOAD,
        'details_json'    => [],
    ]);
    $old = ['version' => 4, 'providers' => [[
        'provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready',
    ]]];
    $enrollment = Enrollment::factory()->create([
        'product_delivery_option_id' => $option->id,
        'provisioning_plan'          => $old,
        'provisioning_data'          => ['custom' => 'preserved'],
    ]);
    $enrollment->updateQuietly(['provisioning_plan' => $old]);
    $staff  = Staff::factory()->create();
    $action = app(ManualProvisioningRecoveryAction::class);

    $preview = $action->preview($enrollment);
    expect($preview->current_version)->toBe(4)
        ->and($preview->next_version)->toBe(5)
        ->and($preview->removed)->toBe(['skyroom'])
        ->and($preview->added)->toBe([])
        ->and($preview->changed)->toBe([]);

    $result = $action->apply($enrollment, true, $staff->id);

    expect($result->provisioning_plan['version'])->toBe(5)
        ->and($result->provisioning_plan['providers'])->toBe([])
        ->and($result->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($result->provisioning_data['custom'])->toBe('preserved')
        ->and($result->provisioning_data['plan_history'])->toEqual([[
            'version'    => 4,
            'plan'       => $old,
            'staff_id'   => $staff->id,
            'applied_at' => now()->toISOString(),
        ]]);
});

it('rejects historical preview, confirmed apply, and system apply without changing its plan', function (): void {
    $customer = App\Models\User::factory()->create();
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
        'name'                       => 'Legacy recovery course',
        'sku'                        => 'legacy-recovery-1',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'              => 'Legacy recovery course',
            'short_name'        => 'Legacy recovery',
            'delivery_method'   => DeliveryMethodEnum::LMS_MOODLE->value,
            'fulfillment_type'  => 'online_service',
            'price'             => 1000,
            'details_json'      => ['moodle_course_id' => 777],
            'legacy_product_id' => 777,
            'uuid'              => 'legacy-recovery-course-777',
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $customer->id,
        'product_delivery_option_id' => null,
        'provisioning_plan'          => ['version' => 3, 'providers' => [], 'status' => 'healthy'],
    ]);
    $plan   = $enrollment->provisioning_plan;
    $action = app(ManualProvisioningRecoveryAction::class);

    expect(fn () => $action->preview($enrollment))->toThrow(ValidationException::class)
        ->and(fn () => $action->apply($enrollment, true, Staff::factory()->create()->id))->toThrow(ValidationException::class)
        ->and(fn () => $action->applyAsSystem($enrollment))->toThrow(ValidationException::class);

    expect($enrollment->fresh()->provisioning_plan)->toEqual($plan)
        ->and(ProvisioningAttempt::query()->where('enrollment_id', $enrollment->id)->exists())->toBeFalse();
});

it('does not replace a provisioning plan without confirmation', function (): void {
    $enrollment = Enrollment::factory()->create();
    $oldPlan    = $enrollment->provisioning_plan;
    $oldData    = $enrollment->provisioning_data;

    try {
        app(ManualProvisioningRecoveryAction::class)->apply($enrollment, false, Staff::factory()->create()->id);
        $this->fail('An unconfirmed rebuild must be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('confirm');
    }

    expect($enrollment->fresh()->provisioning_plan)->toEqual($oldPlan)
        ->and($enrollment->fresh()->provisioning_data)->toEqual($oldData);
});

it('rejects invalid provider references without recording a manual resolution', function (ProvisioningProviderEnum $provider, array $references): void {
    $plan = ['version' => 1, 'providers' => [[
        'provider' => $provider->value, 'applicable' => true, 'readiness' => 'ready',
    ]]];
    $enrollment = Enrollment::factory()->create(['provisioning_plan' => $plan]);
    $enrollment->updateQuietly(['provisioning_plan' => $plan]);

    try {
        app(ManualProvisioningRecoveryAction::class)->resolve(
            $enrollment,
            new ManualProvisioningResolutionData($provider, $references, 'Verified by staff'),
            Staff::factory()->create()->id,
        );
        $this->fail('Invalid references must be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('references');
    }

    expect($enrollment->provisioningAttempts()->count())->toBe(0);
})->with([
    'zero room'              => [ProvisioningProviderEnum::SKYROOM, ['room_id' => 0]],
    'missing moodle course'  => [ProvisioningProviderEnum::MOODLE, ['moodle_user_id' => 1]],
    'negative quiz user'     => [ProvisioningProviderEnum::MOODLE_QUIZ, ['moodle_user_id' => -1, 'moodle_course_id' => 2]],
    'missing IMS enrollment' => [ProvisioningProviderEnum::IMS, ['ims_student_id' => 1]],
    'blank license'          => [ProvisioningProviderEnum::SPOTPLAYER, ['license_key' => ' ']],
]);
