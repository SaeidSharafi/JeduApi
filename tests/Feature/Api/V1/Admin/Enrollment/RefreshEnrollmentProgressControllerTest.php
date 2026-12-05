<?php

declare(strict_types=1);

use App\Actions\Admin\Enrollment\RefreshEnrollmentProgressAction;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Jobs\Provisioning\SyncLmsEightProgressJob;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Traits\AuthTestTrait;

uses(AuthTestTrait::class);

mutates(RefreshEnrollmentProgressAction::class);

beforeEach(function (): void {
    Queue::fake();
});

it('dispatches an unthrottled lms eight progress refresh', function (): void {
    $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

    $enrollment = lmsEightEnrollmentForProgressRefresh();

    $url = route('api.v1.admin.enrollments.refresh-progress', ['enrollment' => $enrollment->id]);

    $this->postJson($url)
        ->assertOk()
        ->assertJsonPath('data.provider', 'lms_eight');

    // Support forcing the refresh must not be limited by the panel throttle.
    $this->postJson($url)->assertOk();

    Queue::assertPushed(SyncLmsEightProgressJob::class, 2);
});

it('rejects a progress refresh for a non lms eight enrollment', function (): void {
    $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

    $deliveryOption = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_MOODLE),
    ]);
    $enrollment = Enrollment::factory()->create([
        'product_delivery_option_id' => $deliveryOption->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
    ]);

    $this->postJson(route('api.v1.admin.enrollments.refresh-progress', ['enrollment' => $enrollment->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['enrollment']);

    Queue::assertNotPushed(SyncLmsEightProgressJob::class);
});

it('forbids a progress refresh without the provisioning retry permission', function (): void {
    $this->authorized_user([]);

    $enrollment = lmsEightEnrollmentForProgressRefresh();

    $this->postJson(route('api.v1.admin.enrollments.refresh-progress', ['enrollment' => $enrollment->id]))
        ->assertForbidden();

    Queue::assertNotPushed(SyncLmsEightProgressJob::class);
});

// ─── Helper ───────────────────────────────────────────────────────────────────

function lmsEightEnrollmentForProgressRefresh(): Enrollment
{
    $deliveryOption = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
        'details_json'     => ['lms_course_id' => 88],
    ]);

    return Enrollment::factory()->create([
        'product_delivery_option_id' => $deliveryOption->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_data'          => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
        ]]],
    ]);
}
