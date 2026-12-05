<?php

declare(strict_types=1);

use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Jobs\Provisioning\SyncLmsEightProgressJob;
use App\Models\Enrollment;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\User;
use App\Services\Fakes\FakeLmsEightService;
use Illuminate\Support\Facades\RateLimiter;

mutates(SyncLmsEightProgressJob::class);

it('writes progress and joins module titles and urls from the stored reference', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $client = new FakeLmsEightService();
    app()->instance(LmsEightClientContract::class, $client);

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    $sync = data_get($enrollment->provisioning_data, 'providers.lms_eight.sync');

    expect($sync)->not->toBeNull()
        ->and($sync['progress_percent'])->toBe(42.5)
        ->and($sync['completed'])->toBeFalse()
        ->and($sync['course_grade'])->toBe(78.25)
        ->and($sync['synced_at'])->not->toBeNull()
        ->and($sync['modules'])->toHaveCount(2)
        ->and($sync['modules'][0])->toMatchArray([
            'id'               => 'lesson_1',
            'type'             => 'lesson',
            'title'            => 'Lesson 1',
            'status'           => 'completed',
            'progress_percent' => 100.0,
            'grade_percent'    => null,
            'url'              => 'https://window.eight.ir/learn/88/lesson_1',
        ])
        ->and($sync['modules'][1])->toMatchArray([
            'id'               => 'quiz_1',
            'type'             => 'quiz',
            'title'            => 'Quiz 1',
            'status'           => 'attempted',
            'progress_percent' => null,
            'grade_percent'    => 65.0,
            'url'              => 'https://window.eight.ir/learn/88/quiz_1',
        ]);

    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.status'))->toBe('success');
});

it('returns when the enrollment does not exist', function (): void {
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldNotReceive('isReady');
    $client->shouldNotReceive('getCourseProgress');

    (new SyncLmsEightProgressJob(999999))->handle($client);
});

it('returns before any provider call when the client is not ready', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnFalse();
    $client->shouldNotReceive('getCourseProgress');
    $client->shouldNotReceive('listCourseModules');

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.sync'))->toBeNull();
});

it('returns when no complete lms eight reference is stored', function (): void {
    $enrollment = createLmsEightEnrollmentForSync([
        'provisioning_data' => ['providers' => ['lms_eight' => ['status' => 'success']]],
    ]);

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldNotReceive('getCourseProgress');

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.sync'))->toBeNull();
});

it('treats a lapsed access window as unavailable results instead of a failed sync', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldReceive('getCourseProgress')->once()->andThrow(
        new ResourceNotProvisionedException('No live access.')
    );
    $client->shouldNotReceive('listCourseModules');

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.sync'))->toBeNull()
        ->and(data_get($enrollment->provisioning_data, 'providers.lms_eight.status'))->toBe('success');
});

it('propagates a provider outage so the queue can retry it', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldReceive('getCourseProgress')->once()->andThrow(
        new RecoverableProvisioningException('Provider unavailable.')
    );

    expect(fn (): mixed => (new SyncLmsEightProgressJob($enrollment->id))->handle($client))
        ->toThrow(RecoverableProvisioningException::class);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.sync'))->toBeNull()
        ->and(data_get($enrollment->provisioning_data, 'providers.lms_eight.status'))->toBe('success');
});

it('returns the configured backoff values', function (): void {
    expect((new SyncLmsEightProgressJob(1))->backoff())->toBe([60, 180]);
});

it('clears the same throttle key used at dispatch when it finally fails', function (): void {
    RateLimiter::shouldReceive('clear')->once()->with('throttle:lms-eight-sync:42');

    (new SyncLmsEightProgressJob(42))->failed(new RuntimeException('sync failed'));
});

// ─── Helper ───────────────────────────────────────────────────────────────────

/**
 * @param  array<string, mixed>  $overrides
 */
function createLmsEightEnrollmentForSync(array $overrides = []): Enrollment
{
    $deliveryOption = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
        'product_id'       => Product::factory()->withCourse(),
        'access_days'      => 30,
        'details_json'     => ['lms_course_id' => 88],
    ]);

    $enrollment = createEnrollment(
        User::factory()->create(),
        DeliveryMethodEnum::LMS_EIGHT,
        deliveryOption: $deliveryOption,
    );

    $enrollment->forceFill(array_merge([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => today()->subDay(),
        'access_end_date'   => null,
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => [
                'lms_username'  => 'nc0012345678',
                'lms_course_id' => 88,
                'course_url'    => 'https://window.eight.ir/learn/88',
            ],
        ]]],
    ], $overrides))->saveQuietly();

    return $enrollment;
}
