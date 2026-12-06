<?php

declare(strict_types=1);

use App\Contracts\Cache\CacheStore;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\System\CacheKey;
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

it('joins numeric module ids and appends a numeric progress-only module', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldReceive('getCourseProgress')->once()->andReturn([
        'progress_percent' => 50.0,
        'completed'        => false,
        'grade_percent'    => null,
        'modules'          => [
            ['id' => 1, 'type' => 'video', 'status' => 'in_progress', 'progress_percent' => 50.0, 'grade_percent' => null],
            ['id' => '7', 'type' => 'project', 'status' => 'attempted', 'progress_percent' => 10.0, 'grade_percent' => null],
        ],
    ]);
    $client->shouldReceive('listCourseModules')->once()->andReturn([
        ['id' => '1', 'type' => 'lesson', 'title' => 'Lesson 1', 'url' => 'https://window.eight.ir/learn/88/lesson_1'],
        ['id' => 'quiz_2', 'type' => 'quiz', 'title' => 'Quiz 2', 'url' => null],
    ]);

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    $modules = data_get($enrollment->provisioning_data, 'providers.lms_eight.sync.modules');

    expect($modules)->toHaveCount(3)
        ->and($modules[0])->toMatchArray([
            'id'               => '1',
            'type'             => 'lesson',
            'title'            => 'Lesson 1',
            'status'           => 'in_progress',
            'progress_percent' => 50.0,
        ])
        ->and($modules[1])->toMatchArray([
            'id'     => 'quiz_2',
            'title'  => 'Quiz 2',
            'status' => 'not_started',
            'url'    => null,
        ])
        ->and($modules[2])->toMatchArray([
            'id'     => '7',
            'type'   => 'project',
            'title'  => '',
            'status' => 'attempted',
            'url'    => null,
        ]);
});

it('keeps the previous sync when the provider returns an empty progress body', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();

    $fake = new FakeLmsEightService();
    (new SyncLmsEightProgressJob($enrollment->id))->handle($fake);
    $enrollment->refresh();
    $previous = data_get($enrollment->provisioning_data, 'providers.lms_eight.sync');
    expect($previous)->not->toBeNull();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldReceive('getCourseProgress')->once()->andReturn([]);
    $client->shouldReceive('listCourseModules')->once()->andReturn([]);

    (new SyncLmsEightProgressJob($enrollment->id))->handle($client);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.sync'))->toBe($previous);
});

it('leaves the Moodle quiz cache intact after an Eight sync', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();
    $cache      = app(CacheStore::class);
    $cache->put(CacheKey::StudentQuizzes, ['userId' => $enrollment->customer_id], ['stale']);

    (new SyncLmsEightProgressJob($enrollment->id))->handle(new FakeLmsEightService());

    expect($cache->get(CacheKey::StudentQuizzes, ['userId' => $enrollment->customer_id]))->toBe(['stale']);
});

it('releases progress at the advertised delay when another attempt is available', function (): void {
    $enrollment = createLmsEightEnrollmentForSync();
    $client     = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isReady')->once()->andReturnTrue();
    $client->shouldReceive('getCourseProgress')->once()->andThrow(
        new RecoverableProvisioningException('Rate limited.', 429, null, ['retry_after' => 42])
    );
    $client->shouldNotReceive('listCourseModules');

    $job = (new SyncLmsEightProgressJob($enrollment->id))->withFakeQueueInteractions();
    $job->handle($client);

    $job->assertReleased(42);
    expect(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.sync'))->toBeNull();
});

it('clears the panel throttle when sync finally fails', function (): void {
    $key = SyncLmsEightProgressJob::throttleKey(42);
    RateLimiter::hit($key, 300);
    expect(RateLimiter::tooManyAttempts($key, 1))->toBeTrue();

    (new SyncLmsEightProgressJob(42))->failed(new RuntimeException('sync failed'));

    expect(RateLimiter::tooManyAttempts($key, 1))->toBeFalse();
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
