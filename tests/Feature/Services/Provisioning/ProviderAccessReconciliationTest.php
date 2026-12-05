<?php

declare(strict_types=1);

use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\Queue;

it('leaves a staff access change for manual reconciliation when the provider cannot update access', function (ProvisioningProviderEnum $provider, array $reference): void {
    Queue::fake([ProvisionEnrollmentProviderJob::class]);
    $enrollment = Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
    $enrollment->update([
        'provisioning_plan' => ['providers' => [['provider' => $provider->value, 'applicable' => true, 'readiness' => 'ready']]],
        'provisioning_data' => ['providers' => [$provider->value => ['status' => 'success', 'data' => $reference]]],
    ]);

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason' => 'Extended by staff',
        'status' => EnrollmentStatusEnum::ACTIVE->value,
    ]);

    $attempt = $enrollment->provisioningAttempts()->sole();
    expect($attempt->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'reconciliation.status'))->toBe('manual_action_required');
    Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
})->with([
    'Moodle Quiz' => [ProvisioningProviderEnum::MOODLE_QUIZ, ['moodle_user_id' => 42, 'moodle_username' => 'nc123', 'moodle_course_id' => 99]],
    'IMS'         => [ProvisioningProviderEnum::IMS, ['course_code' => '101', 'ims_student_id' => 42, 'ims_enrollment_id' => 99]],
    'SpotPlayer'  => [ProvisioningProviderEnum::SPOTPLAYER, ['spot_id' => 'asset-1', 'license_key' => 'test-license']],
]);
