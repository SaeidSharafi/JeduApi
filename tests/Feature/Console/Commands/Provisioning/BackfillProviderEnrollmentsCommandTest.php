<?php

declare(strict_types=1);

use App\Console\Commands\Provisioning\BackfillProviderEnrollmentsCommand;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\System\SettingKeyEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Queue;

mutates(BackfillProviderEnrollmentsCommand::class);

function deferredLmsEightEnrollment(): Enrollment
{
    $enrollment = createEnrollment(User::factory()->create(), DeliveryMethodEnum::LMS_EIGHT);

    $enrollment->forceFill([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'provisioning_data' => [],
    ])->saveQuietly();

    return $enrollment->fresh();
}

function enableLmsEightProvider(): void
{
    Setting::query()->updateOrCreate(
        ['key' => SettingKeyEnum::LMS_EIGHT->value],
        [
            'value' => ['enabled' => true, 'base_url' => 'https://apiwindow.eight.ir/api/shop/v1', 'api_key' => 'test-key', 'origin' => 'https://api.eight.ir', 'timeout' => 15],
            'type'  => 'json',
            'group' => 'integrations',
        ],
    );

    app(SettingsService::class)->forget();
}

it('does not dispatch or rebuild while the provider is not configured', function (): void {
    $enrollment = deferredLmsEightEnrollment();
    Queue::fake();

    $this->artisan('provisioning:backfill', ['provider' => 'lms_eight'])->assertSuccessful();

    Queue::assertNothingPushed();
    expect($enrollment->fresh()->provisioning_plan['version'])->toBe(1);
});

it('rebuilds the stale plan and dispatches a retry once the provider is ready', function (): void {
    $enrollment = deferredLmsEightEnrollment();
    enableLmsEightProvider();
    Queue::fake();

    $this->artisan('provisioning:backfill', ['provider' => 'lms_eight'])->assertSuccessful();

    Queue::assertPushed(ProvisionEnrollmentProviderJob::class);

    $fresh = $enrollment->fresh();

    expect(collect($fresh->provisioning_plan['providers'])->firstWhere('provider', 'lms_eight')['readiness'])
        ->toBe('ready')
        ->and($fresh->provisioning_plan['version'])->toBe(2)
        ->and($fresh->provisioning_data['plan_history'])->toHaveCount(1)
        ->and($fresh->provisioningAttempts()->where('provider', 'lms_eight')->count())->toBe(1);
});

it('skips enrollments that are already provisioned', function (): void {
    $enrollment = deferredLmsEightEnrollment();
    enableLmsEightProvider();
    $enrollment->forceFill([
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status'           => 'success',
            'attempt_sequence' => 1,
            'data'             => ['lms_enrollment_id' => 5],
        ]]],
    ])->saveQuietly();
    Queue::fake();

    $this->artisan('provisioning:backfill', ['provider' => 'lms_eight'])->assertSuccessful();

    Queue::assertNothingPushed();
    expect($enrollment->fresh()->provisioning_plan['version'])->toBe(1);
});

it('reports a dry run without rebuilding plans or dispatching jobs', function (): void {
    $enrollment = deferredLmsEightEnrollment();
    enableLmsEightProvider();
    Queue::fake();

    $this->artisan('provisioning:backfill', ['provider' => 'lms_eight', '--dry-run' => true])
        ->assertSuccessful();

    Queue::assertNothingPushed();
    expect($enrollment->fresh()->provisioning_plan['version'])->toBe(1);
});

it('rejects a provider that has no delivery method to scan', function (): void {
    $this->artisan('provisioning:backfill', ['provider' => 'ims'])->assertFailed();
});
