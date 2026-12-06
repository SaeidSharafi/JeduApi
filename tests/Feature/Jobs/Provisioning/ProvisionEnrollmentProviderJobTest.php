<?php

declare(strict_types=1);

use App\Actions\Shop\Student\GetJoinUrlAction;
use App\Contracts\Cache\CacheStore;
use App\Contracts\Integrations\ImsClientContract;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Integrations\MoodleClientContract;
use App\Contracts\Integrations\NiliroomClientContract;
use App\Contracts\Integrations\SkyroomClientContract;
use App\Contracts\Integrations\SpotPlayerClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Data\Provisioning\References\MoodleQuizProvisioningReference;
use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Data\Shop\Student\Blocks\LmsMoodleBlockData;
use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProviderKeySourceEnum;
use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Enums\System\CacheKey;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Jobs\Provisioning\RevokeEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductDeliveryOption;
use App\Models\ProviderIdentity;
use App\Models\Staff;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Fakes\FakeImsService;
use App\Services\Fakes\FakeMoodleService;
use App\Services\Fakes\FakeNiliroomService;
use App\Services\Fakes\FakeSkyroomService;
use App\Services\Fakes\FakeSpotPlayerService;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\EnrollmentRevocationService;
use App\Services\Provisioning\ProviderCapabilities;
use App\Services\Provisioning\ProviderIdentityService;
use App\Services\Provisioning\Providers\MoodleProvisioningProvider;
use App\Services\Provisioning\Providers\MoodleQuizProvisioningProvider;
use App\Services\Provisioning\Providers\SpotPlayerProvisioningProvider;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Queue;

mutates(ProvisionEnrollmentProviderJob::class);
mutates(ProvisioningAttemptService::class);

function reconciliationEnrollment(string $provider, array $data = []): Enrollment
{
    $enrollment = Enrollment::factory()->create([
        'enrollment_status'   => EnrollmentStatusEnum::ACTIVE,
        'provisioning_status' => ProvisioningStatusEnum::HEALTHY,
    ]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [['provider' => $provider, 'applicable' => true, 'readiness' => 'ready']],
        ],
        'provisioning_data' => ['providers' => [$provider => ['status' => 'success', 'data' => $data]]],
    ]);

    return $enrollment->fresh();
}

it('runs Moodle through the provider boundary and activates the enrollment', function (): void {
    $enrollment = Enrollment::factory()->create([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
    ]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [
                [
                    'provider'            => 'moodle',
                    'applicable'          => true,
                    'readiness'           => 'ready',
                    'configuration_issue' => null,
                ],
            ],
            'status'      => ProvisioningStatusEnum::READY->value,
            'resolved_at' => now()->toISOString(),
        ],
    ]);

    $provider = $this->mock(MoodleProvisioningProvider::class);
    $provider->shouldReceive('profileRequirements')->andReturn([]);
    $provider->shouldReceive('capabilities')->andReturn(new ProviderCapabilities(true, true, true, true));
    $provider->shouldReceive('identityProvider')->andReturn('moodle');
    $provider->shouldReceive('resolveIdentity')->andReturn(new ProviderIdentityData('student', null, ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('identityFromReference')->andReturn(new ProviderIdentityData('student', '42', ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('provision')->once()->withArgs(fn (Enrollment $value): bool => $value->is($enrollment))
        ->andReturn(new MoodleProvisioningReference(
            moodle_user_id: 42,
            moodle_username: 'student',
            moodle_course_id: 99,
            login_path: '/my/',
        ));

    $attempt = app(ProvisioningAttemptService::class)->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        app(ProvisioningAttemptService::class),
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    );

    $enrollment->refresh();
    $attempt->refresh();

    expect($attempt->status->value)->toBe('succeeded')
        ->and($enrollment->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and(data_get($enrollment->provisioning_data, 'providers.moodle.data.moodle_user_id'))->toBe(42)
        ->and(data_get($enrollment->provisioning_data, 'providers.moodle.data'))->not->toHaveKey('raw_payload');
});

it('provisions Moodle with the simulated client through the queued lifecycle', function (): void {
    app()->instance(
        MoodleClientContract::class,
        new FakeMoodleService(app(SettingsService::class)),
    );
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
        'details_json'    => ['moodle_course_id' => 321],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    $orderItem->order->customer->update([
        'civil_id'      => ' ۰۰۱-۲۳۴-۵۶۷۸ ',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);
    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    $firstData = data_get($enrollment->provisioning_data, 'providers.moodle.data');

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($firstData['moodle_user_id'])->toBe(1000 + $enrollment->customer_id)
        ->and($firstData['moodle_username'])->toBe('nc0012345678')
        ->and($firstData['moodle_course_id'])->toBe(321)
        ->and($firstData)->not->toHaveKey('raw_payload');

    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY);
    (new ProvisionEnrollmentProviderJob($retry->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($retry->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data.moodle_user_id'))
        ->toBe($firstData['moodle_user_id'])
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data.moodle_username'))
        ->toBe('nc0012345678');
});

function moodleWindowEnrollment(?int $accessDays, ?string $accessStart, ?string $accessEnd): Enrollment
{
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
        'details_json'    => ['moodle_course_id' => 321],
        'access_days'     => $accessDays,
    ]);
    $orderItem  = OrderItem::factory()->create(['product_delivery_option_id' => $option->id]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'access_start_date'          => $accessStart,
        'access_end_date'            => $accessEnd,
    ]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    return $enrollment->fresh();
}

it('grants Moodle the access window derived from the delivery duration', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([42, 'student']);
    $client->shouldReceive('getCourse')->with(321)->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('enrollUser')->once()->with(42, 321, 1767213000, 1769891399, 5);
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.window'))->toEqual([
            'start' => '2025-12-31T20:30:00.000000Z',
            'end'   => '2026-01-31T20:29:59.999999Z',
        ])
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data'))->toMatchArray([
            'moodle_user_id'   => 42,
            'moodle_username'  => 'student',
            'moodle_course_id' => 321,
            'course_url'       => 'https://moodle.test/course/321',
            'login_path'       => '/login',
        ]);
});

it('grants Moodle no end instant when the access window is unlimited', function (): void {
    $enrollment = moodleWindowEnrollment(null, '2026-01-01', null);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([42, 'student']);
    $client->shouldReceive('getCourse')->with(321)->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('enrollUser')->once()->with(42, 321, 1767213000, null, 5);
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED);
});

it('rejects an impossible access window before any provider call', function (): void {
    $enrollment = moodleWindowEnrollment(null, '2026-06-01', '2026-01-01');

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldNotReceive('isEnabled');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.invalid_access_window'));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED);
});

it('records a missing required profile field as manual action before calling the provider', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $enrollment->customer->forceFill(['civil_id_type' => null])->save();

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldNotReceive('findOrCreateUser');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(
        UnrecoverableProvisioningException::class,
        __('messages.provisioning.profile_requirement_missing', ['field' => 'civil_id_type']),
    );

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED);
});

it('calls IMS without the profile fields IMS never required', function (): void {
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::IN_PERSON,
        'details_json'    => ['ims_course_code' => 'IMS-PROFILE-1'],
    ]);
    $orderItem = OrderItem::factory()->create(['product_delivery_option_id' => $option->id]);
    Payment::factory()->create([
        'order_id'    => $orderItem->order_id,
        'customer_id' => $orderItem->order->customer_id,
        'amount'      => 1000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);
    $enrollment->customer->forceFill(['civil_id_type' => null])->save();

    $client = $this->mock(ImsClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('storeStudent')->once()->andReturn(['data' => ['student_id' => 7]]);
    $client->shouldReceive('storeEnrollment')->once()->andReturn(['data' => ['enrollment_id' => 9]]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::IMS);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.data.ims_student_id'))->toBe(7)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.status'))->toBe('success');
});

it('re-grants the resolved window during active reconciliation and records the replacement learner id', function (): void {
    config(['queue.default' => 'sync']);
    $enrollment = moodleWindowEnrollment(null, '2026-01-01', null);
    $enrollment->customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    $identity = ProviderIdentity::factory()->for($enrollment->customer)->create([
        'provider'    => 'moodle',
        'key'         => 'nc0012345678',
        'external_id' => '42',
        'key_source'  => ProviderKeySourceEnum::DERIVED,
    ]);
    $enrollment->update([
        'provisioning_data' => ['providers' => ['moodle' => [
            'status' => 'success',
            'data'   => ['moodle_user_id' => 42, 'moodle_username' => 'nc0012345678', 'moodle_course_id' => 99],
            'window' => ['start' => '2025-12-31T20:30:00.000000Z', 'end' => '2026-01-31T20:29:59.999999Z'],
            'sync'   => ['completed' => true],
        ]]],
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findUsernameById')->once()->with(42)->andReturnNull();
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([77, 'nc0012345678']);
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('enrollUser')->once()->with(77, 99, 1767213000, null, 5);

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason'            => 'Dates corrected',
        'status'            => 'active',
        'access_start_date' => '2024-01-01',
        'access_end_date'   => '2024-12-31',
    ]);

    $attempt = $enrollment->provisioningAttempts()->sole();
    expect($attempt->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED);
    expect($identity->refresh()->external_id)->toBe('77');
    expect($enrollment->refresh()->provisioning_data)
        ->toHaveKey('reconciliation.status', 'succeeded')
        ->toHaveKey('providers.moodle.data.moodle_user_id', 77)
        ->toHaveKey('providers.moodle.window.end', null)
        ->toHaveKey('providers.moodle.sync.completed', true);
});

function enrollmentWithConfirmedMoodleWindow(): Enrollment
{
    $enrollment = moodleWindowEnrollment(null, '2026-01-01', '2026-02-28');
    $enrollment->customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    $enrollment->update([
        'provisioning_status' => ProvisioningStatusEnum::HEALTHY,
        'provisioning_data'   => ['providers' => ['moodle' => [
            'status' => 'success',
            'data'   => (new MoodleProvisioningReference(
                moodle_user_id: 42, moodle_username: 'nc0012345678', moodle_course_id: 99,
            ))->toArray(),
            'window' => ['start' => '2025-12-31T20:30:00.000000Z', 'end' => '2026-01-31T20:29:59.999999Z'],
            'sync'   => ['completed' => true, 'course_grade' => 80],
        ]]],
    ]);

    return $enrollment->refresh();
}

it('keeps the previous Moodle window and progress when reconciliation removes access', function (): void {
    config(['queue.default' => 'sync']);
    $enrollment = enrollmentWithConfirmedMoodleWindow();
    $enrollment->update(['enrollment_status' => EnrollmentStatusEnum::SUSPENDED]);
    $confirmed = data_get($enrollment->provisioning_data, 'providers.moodle');
    $client    = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('unenrollUser')->once()->with(42, 99);

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason' => 'Access suspended',
        'status' => 'suspended',
    ]);

    $enrollment->refresh();
    expect(data_get($enrollment->provisioning_data, 'reconciliation.status'))->toBe('succeeded');
    expect(data_get($enrollment->provisioning_data, 'providers.moodle'))->toMatchArray($confirmed);
    expect($enrollment->customer->providerIdentities()->exists())->toBeFalse();
});

it('provisions IMS with stable simulated references through the queued lifecycle', function (): void {
    app()->instance(ImsClientContract::class, new FakeImsService());
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::IN_PERSON,
        'details_json'    => ['ims_course_code' => 'IMS-E2E-76'],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    Payment::factory()->create([
        'order_id'    => $orderItem->order_id,
        'customer_id' => $orderItem->order->customer_id,
        'amount'      => $orderItem->total ?: 1000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::IMS);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    $firstData = data_get($enrollment->provisioning_data, 'providers.ims.data');

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($firstData['course_code'])->toBe('IMS-E2E-76')
        ->and($firstData['ims_student_id'])->toBeInt()
        ->and($firstData['ims_enrollment_id'])->toBeInt()
        // IMS has no window capability, so no granted window is stored.
        ->and(data_get($enrollment->provisioning_data, 'providers.ims'))->not->toHaveKey('window');

    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY,
        provider: ProvisioningProviderEnum::IMS);
    (new ProvisionEnrollmentProviderJob($retry->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($retry->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.data.ims_student_id'))
        ->toBe($firstData['ims_student_id'])
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.data.ims_enrollment_id'))
        ->toBe($firstData['ims_enrollment_id']);
});

it('re-creates an IMS student the provider no longer knows and retries the enrollment once', function (): void {
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::IN_PERSON,
        'details_json'    => ['ims_course_code' => 'IMS-RETRY-1'],
    ]);
    $orderItem = OrderItem::factory()->create(['product_delivery_option_id' => $option->id]);
    Payment::factory()->create([
        'order_id'    => $orderItem->order_id,
        'customer_id' => $orderItem->order->customer_id,
        'amount'      => 1000,
        'status'      => PaymentStatusEnum::COMPLETED,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);
    ProviderIdentity::factory()->for($enrollment->customer)->create([
        'provider'    => 'ims',
        'key'         => null,
        'external_id' => '7',
        'key_source'  => ProviderKeySourceEnum::ASSIGNED,
    ]);

    $client = $this->mock(ImsClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('storeStudent')->once()->andReturn(['data' => ['student_id' => 11]]);
    $calls = 0;
    $client->shouldReceive('storeEnrollment')->twice()->andReturnUsing(function () use (&$calls): array {
        $calls++;
        if ($calls === 1) {
            throw UnrecoverableProvisioningException::unknownLearner('student not found', 404, ['http_status' => 404]);
        }

        return ['data' => ['enrollment_id' => 9]];
    });

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::IMS);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.data.ims_student_id'))->toBe(11)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.ims.data.ims_enrollment_id'))->toBe(9)
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->value('external_id'))->toBe('11');
});

it('provisions Moodle Quiz with stable simulated references through the queued lifecycle', function (): void {
    app()->instance(
        MoodleClientContract::class,
        new FakeMoodleService(app(SettingsService::class)),
    );
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::DIRECT_DOWNLOAD,
        'details_json'    => ['moodle_quiz_course_id' => 654],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'moodle_quiz', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::MOODLE_QUIZ);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    $firstData = data_get($enrollment->provisioning_data, 'providers.moodle_quiz.data');

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($firstData['moodle_user_id'])->toBe(1000 + $enrollment->customer_id)
        ->and($firstData['moodle_course_id'])->toBe(654)
        ->and($firstData)->not->toHaveKey('raw_payload')
        // A quiz grant ignores the window, so none is stored for it.
        ->and(data_get($enrollment->provisioning_data, 'providers.moodle_quiz'))->not->toHaveKey('window');

    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY,
        provider: ProvisioningProviderEnum::MOODLE_QUIZ);
    (new ProvisionEnrollmentProviderJob($retry->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($retry->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle_quiz.data.moodle_user_id'))
        ->toBe($firstData['moodle_user_id']);
});

it('provisions SpotPlayer with stable simulated references through the queued lifecycle', function (): void {
    app()->instance(SpotPlayerClientContract::class, new FakeSpotPlayerService());
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
        'details_json'    => ['spot_id' => 'SPOT-E2E-79'],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'spotplayer', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::SPOTPLAYER);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    $firstData = data_get($enrollment->provisioning_data, 'providers.spotplayer.data');

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($firstData['spot_id'])->toBe('SPOT-E2E-79')
        ->and($firstData['license_key'])->toBeString()
        ->and($firstData['player_url'])->toBe('https://app.spotplayer.ir/player/SPOT-E2E-79/')
        ->and($firstData)->not->toHaveKey('raw')
        // SpotPlayer issues a licence, not a windowed grant.
        ->and(data_get($enrollment->provisioning_data, 'providers.spotplayer'))->not->toHaveKey('window');

    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY,
        provider: ProvisioningProviderEnum::SPOTPLAYER);
    (new ProvisionEnrollmentProviderJob($retry->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($retry->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.spotplayer.data.license_key'))
        ->toBe($firstData['license_key'])
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.spotplayer.data.player_url'))
        ->toBe($firstData['player_url']);
});

it('serves a live_session_niliroom seminar from Niliroom without provisioning it', function (): void {
    app()->instance(NiliroomClientContract::class, new FakeNiliroomService());
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
        'details_json'    => ['nili_room_id' => 'NILI-E2E-80'],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
    ]);

    expect(app(ProvisioningPlanResolver::class)->resolve($option)['providers'])->toBe([])
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);

    expect(app(GetJoinUrlAction::class)->handle($enrollment)->url)->toContain('room_id=NILI-E2E-80');
});

it('provisions Skyroom with stable simulated room and customer data through the queued lifecycle', function (): void {
    app()->instance(SkyroomClientContract::class, new FakeSkyroomService());
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::LIVE_SESSION_SKYROOM,
        'details_json'    => ['room_id' => 8101],
    ]);
    $orderItem = OrderItem::factory()->create([
        'product_delivery_option_id' => $option->id,
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::SKYROOM);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    $firstData = data_get($enrollment->provisioning_data, 'providers.skyroom.data');
    $joinUrl   = app(GetJoinUrlAction::class)->handle($enrollment)->url;

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($firstData)->toHaveKeys(['room_id', 'skyroom_user_id'])
        ->and($firstData['room_id'])->toBe(8101)
        ->and($firstData['skyroom_user_id'])->toBeInt()
        // Skyroom has no window capability, so no granted window is stored.
        ->and(data_get($enrollment->provisioning_data, 'providers.skyroom'))->not->toHaveKey('window')
        ->and($joinUrl)->toContain('room_id=8101')
        ->and($joinUrl)->toContain('user_id=user-'.$enrollment->customer_id);

    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY,
        provider: ProvisioningProviderEnum::SKYROOM);
    (new ProvisionEnrollmentProviderJob($retry->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($retry->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.skyroom.data'))
        ->toBe($firstData);
});

it('runs SpotPlayer through the provider boundary and stores only safe references', function (): void {
    $enrollment = Enrollment::factory()->create([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan' => [
            'version'     => 1,
            'providers'   => [['provider' => 'spotplayer', 'applicable' => true, 'readiness' => 'ready']],
            'status'      => ProvisioningStatusEnum::READY->value,
            'resolved_at' => now()->toISOString(),
        ],
    ]);

    $provider = $this->mock(SpotPlayerProvisioningProvider::class);
    $provider->shouldReceive('profileRequirements')->andReturn([]);
    $provider->shouldReceive('capabilities')->andReturn(new ProviderCapabilities(false, false, false, false));
    $provider->shouldReceive('identityProvider')->andReturn(null);
    $provider->shouldReceive('provision')->once()->andReturn(new SpotPlayerProvisioningReference(
        spot_id: 'SPOT-1',
        license_key: 'LIC-1',
        player_url: 'https://player.test/1',
    ));

    $attempt = app(ProvisioningAttemptService::class)->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::SPOTPLAYER);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(app(ProvisioningAttemptService::class),
        app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    expect($attempt->refresh()->status->value)->toBe('succeeded')
        ->and(data_get($enrollment->provisioning_data, 'providers.spotplayer.data.license_key'))->toBe('LIC-1')
        ->and(data_get($enrollment->provisioning_data, 'providers.spotplayer.data'))->not->toHaveKey('raw');
});

it('runs Moodle Quiz through the provider boundary', function (): void {
    $enrollment = Enrollment::factory()->create([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan' => [
            'version'     => 1,
            'providers'   => [['provider' => 'moodle_quiz', 'applicable' => true, 'readiness' => 'ready']],
            'status'      => ProvisioningStatusEnum::READY->value,
            'resolved_at' => now()->toISOString(),
        ],
    ]);

    $provider = $this->mock(MoodleQuizProvisioningProvider::class);
    $provider->shouldReceive('profileRequirements')->andReturn([]);
    $provider->shouldReceive('capabilities')->andReturn(new ProviderCapabilities(false, true, false, true));
    $provider->shouldReceive('identityProvider')->andReturn('moodle');
    $provider->shouldReceive('resolveIdentity')->andReturn(new ProviderIdentityData('quiz-user', null, ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('identityFromReference')->andReturn(new ProviderIdentityData('quiz-user', '42', ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('provision')->once()->andReturn(new MoodleQuizProvisioningReference(
        moodle_user_id: 42,
        moodle_username: 'quiz-user',
        moodle_course_id: 99,
    ));

    $attempt = app(ProvisioningAttemptService::class)->queue($enrollment, ProvisioningTriggerEnum::PAYMENT,
        provider: ProvisioningProviderEnum::MOODLE_QUIZ);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(app(ProvisioningAttemptService::class),
        app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $enrollment->refresh();
    expect($attempt->refresh()->status->value)->toBe('succeeded')
        ->and(data_get($enrollment->provisioning_data, 'providers.moodle_quiz.data.moodle_course_id'))->toBe(99);
});

it('queues access reconciliation for a provider with an adapter capability', function (): void {
    Queue::fake();
    $enrollment = reconciliationEnrollment('moodle', ['moodle_user_id' => 42, 'moodle_course_id' => 99]);
    $staffId    = Staff::factory()->create()->id;

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason'          => 'Dates corrected', 'status' => 'active', 'access_start_date' => '2026-01-01',
        'access_end_date' => '2026-12-31',
    ], $staffId);

    $attempt = $enrollment->provisioningAttempts()->latest('id')->first();
    expect($attempt?->status)->toBe(ProvisioningAttemptStatusEnum::QUEUED)
        ->and($attempt?->staff_id)->toBe($staffId)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'reconciliation.status'))->toBe('in_progress');
    Queue::assertPushed(ProvisionEnrollmentProviderJob::class);
});

it('leaves unsupported provider access changes for manual action', function (): void {
    Queue::fake();
    $enrollment = reconciliationEnrollment('skyroom', ['room_id' => 10, 'skyroom_user_id' => 42]);
    $staffId    = Staff::factory()->create()->id;

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason' => 'Suspended by staff', 'status' => 'suspended',
    ], $staffId);

    $attempt = $enrollment->provisioningAttempts()->latest('id')->first();
    expect($attempt?->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and($attempt?->failure_message)->toContain('Suspended by staff')
        ->and($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'reconciliation.status'))
        ->toBe('manual_action_required');
    Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
});

it('preserves partial reconciliation health when one provider remains manual', function (): void {
    Queue::fake();
    $enrollment = reconciliationEnrollment('moodle', ['moodle_user_id' => 42, 'moodle_course_id' => 99]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
                ['provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready'],
            ],
        ],
        'provisioning_data' => [
            'providers' => [
                'moodle'  => ['status' => 'success', 'data' => ['moodle_user_id' => 42, 'moodle_course_id' => 99]],
                'skyroom' => ['status' => 'success', 'data' => ['room_id' => 10, 'skyroom_user_id' => 42]],
            ],
        ],
    ]);

    app(ProvisioningAttemptService::class)->recordAccessReconciliation($enrollment, [
        'reason' => 'Reconcile mixed providers', 'status' => 'active',
    ]);
    $moodleAttempt  = $enrollment->provisioningAttempts()->where('provider', 'moodle')->latest('id')->firstOrFail();
    $runningAttempt = app(ProvisioningAttemptService::class)->start($moodleAttempt->id);
    app(ProvisioningAttemptService::class)->succeed(
        $runningAttempt,
        new MoodleProvisioningReference(moodle_user_id: 42, moodle_username: 'student', moodle_course_id: 99),
        new AccessWindow(null, null),
    );

    expect(data_get($enrollment->fresh()->provisioning_data, 'reconciliation.status'))->toBe('manual_action_required');
});

it('keeps local access authoritative when reconciliation fails', function (): void {
    Queue::fake();
    $enrollment = reconciliationEnrollment('moodle', ['moodle_user_id' => 42, 'moodle_course_id' => 99]);
    $staffId    = Staff::factory()->create()->id;

    $attemptService = app(ProvisioningAttemptService::class);
    $attemptService->recordAccessReconciliation($enrollment, ['reason' => 'Date correction', 'status' => 'active'],
        $staffId);
    $attempt = $enrollment->provisioningAttempts()->latest('id')->firstOrFail();

    $runningAttempt = $attemptService->start($attempt->id);
    expect($runningAttempt)->not->toBeNull();
    $attemptService->fail($runningAttempt ?? throw new RuntimeException('Attempt did not start.'),
        new RuntimeException('remote unavailable'));

    expect($enrollment->fresh()->enrollment_status)->toBe(EnrollmentStatusEnum::ACTIVE)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'reconciliation.status'))->toBe('failed');
});

it('does not re-grant an extension queued before a refund and lets the refund revoke the confirmed grant', function (): void {
    Queue::fake([ProvisionEnrollmentProviderJob::class, RevokeEnrollmentProviderJob::class]);
    $enrollment = enrollmentWithConfirmedMoodleWindow();
    $confirmed  = data_get($enrollment->provisioning_data, 'providers.moodle');
    $attempts   = app(ProvisioningAttemptService::class);
    $attempts->recordAccessReconciliation($enrollment, [
        'reason'          => 'Access extended',
        'status'          => 'active',
        'access_end_date' => '2026-02-28',
    ]);
    $attempt = $enrollment->provisioningAttempts()->sole();
    Queue::assertPushed(ProvisionEnrollmentProviderJob::class, fn (ProvisionEnrollmentProviderJob $job): bool => $job->attemptId === $attempt->id);
    $revocations = app(EnrollmentRevocationService::class);
    expect($revocations->begin($enrollment))->toBe([]);
    expect($enrollment->refresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::PENDING);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldNotReceive('findUsernameById');
    $client->shouldNotReceive('enrollUser');
    $client->shouldReceive('unenrollUser')->once()->with(42, 99);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.reconciliation_stale'));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED);
    expect($attempt->failure_metadata)->toMatchArray([
        'kind'             => 'access_reconciliation',
        'requested_status' => 'active',
        'access_end_date'  => '2026-02-28',
    ]);
    $enrollment->refresh();
    expect($enrollment->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY);
    expect(data_get($enrollment->provisioning_data, 'reconciliation.status'))->toBe('manual_action_required');
    expect(data_get($enrollment->provisioning_data, 'providers.moodle'))->toMatchArray($confirmed);

    $revocation = $enrollment->provisioningAttempts()->where('trigger', ProvisioningTriggerEnum::REVOCATION)->sole();
    Queue::assertPushed(RevokeEnrollmentProviderJob::class, fn (RevokeEnrollmentProviderJob $job): bool => $job->attemptId === $revocation->id);
    (new RevokeEnrollmentProviderJob($revocation->id))->handle($attempts, app(ProvisioningProviderRegistry::class), $revocations);

    expect($enrollment->refresh()->revocation_status)->toBe(EnrollmentRevocationStatusEnum::REVOKED);
});

it('drops the customer quiz list after a successful provision without touching the teacher list', function (): void {
    $enrollment = Enrollment::factory()->create([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
    ]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $provider = $this->mock(MoodleProvisioningProvider::class);
    $provider->shouldReceive('profileRequirements')->andReturn([]);
    $provider->shouldReceive('capabilities')->andReturn(new ProviderCapabilities(true, true, true, true));
    $provider->shouldReceive('identityProvider')->andReturn('moodle');
    $provider->shouldReceive('resolveIdentity')->andReturn(new ProviderIdentityData('student', null, ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('identityFromReference')->andReturn(new ProviderIdentityData('student', '42', ProviderKeySourceEnum::DERIVED));
    $provider->shouldReceive('provision')->once()->andReturn(
        new MoodleProvisioningReference(moodle_user_id: 42, moodle_username: 'student', moodle_course_id: 99)
    );

    $cache = app(CacheStore::class);
    $cache->put(CacheKey::StudentQuizzes, ['userId' => $enrollment->customer_id], ['stale']);
    $cache->put(CacheKey::TeacherQuizzes, ['userId' => $enrollment->customer_id], ['stale']);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($cache->get(CacheKey::StudentQuizzes, ['userId' => $enrollment->customer_id]))->toBeNull()
        ->and($cache->get(CacheKey::TeacherQuizzes, ['userId' => $enrollment->customer_id]))->not->toBeNull();
});

it('reuses active provisioning attempts and starts a new sequence after success', function (): void {
    $enrollment = Enrollment::factory()->create();
    $attempts   = app(ProvisioningAttemptService::class);

    $queued = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    expect($attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY)->is($queued))->toBeTrue();

    $running = $attempts->start($queued->id);
    expect($running)->not->toBeNull();
    $attempts->scheduleRetry($running);
    $retry = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY);
    expect($retry->is($queued))->toBeTrue()
        ->and($retry->status)->toBe(ProvisioningAttemptStatusEnum::RETRY_SCHEDULED);

    $runningRetry = $attempts->start($retry->id);
    expect($runningRetry)->not->toBeNull();
    $attempts->succeed(
        $runningRetry,
        new MoodleProvisioningReference(moodle_user_id: 42, moodle_username: 'student', moodle_course_id: 99),
        new AccessWindow(null, null),
    );

    $next = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY);
    expect($next->id)->not->toBe($queued->id)
        ->and($next->sequence)->toBe(2)
        ->and($attempts->start($queued->id))->toBeNull();
});

it('keeps newer provider references when an older running attempt reports a late result', function (): void {
    $enrollment = Enrollment::factory()->create([
        'provisioning_plan' => ['providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']]],
    ]);
    $attempts = app(ProvisioningAttemptService::class);
    $older    = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    $older->forceFill(['status' => ProvisioningAttemptStatusEnum::FAILED])->save();
    $newer        = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY);
    $newerRunning = $attempts->start($newer->id);
    expect($newerRunning)->not->toBeNull();
    $attempts->succeed(
        $newerRunning ?? throw new RuntimeException('New attempt did not start.'),
        new MoodleProvisioningReference(moodle_user_id: 84, moodle_username: 'student', moodle_course_id: 99),
        new AccessWindow(null, null),
    );

    $older->forceFill(['status' => ProvisioningAttemptStatusEnum::RUNNING])->save();
    $attempts->fail($older, new RuntimeException('late provider failure'));
    expect(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle'))
        ->toMatchArray(['attempt_sequence' => 2, 'status' => 'success', 'data' => [
            'moodle_user_id'   => 84,
            'moodle_username'  => 'student',
            'moodle_course_id' => 99,
            'course_url'       => null,
            'login_path'       => null,
            'provisioned_at'   => null,
        ]]);

    $older->forceFill(['status' => ProvisioningAttemptStatusEnum::RUNNING])->save();
    $attempts->succeed(
        $older,
        new MoodleProvisioningReference(moodle_user_id: 11, moodle_username: 'student', moodle_course_id: 12),
        new AccessWindow(null, null),
    );
    expect(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle'))
        ->toMatchArray(['attempt_sequence' => 2, 'status' => 'success', 'data' => [
            'moodle_user_id'   => 84,
            'moodle_username'  => 'student',
            'moodle_course_id' => 99,
            'course_url'       => null,
            'login_path'       => null,
            'provisioned_at'   => null,
        ]]);
});

it('marks aggregate provisioning degraded and redacts secrets in failure metadata', function (): void {
    $enrollment = Enrollment::factory()->create([
        'provisioning_plan' => ['providers' => [
            ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ['provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready'],
        ]],
    ]);
    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    $running  = $attempts->start($attempt->id);
    expect($running)->not->toBeNull();

    $attempts->fail(
        $running ?? throw new RuntimeException('Provisioning attempt did not start.'),
        new RuntimeException('Provider rejected enrollment'),
        metadata: ['http_status' => 503, 'endpoint' => '/enroll', 'private_token' => 'do-not-store',
            'provider_trace_id'  => 'trace-9',
            'validation_errors'  => ['course' => ['not found']]],
    );

    expect($attempt->fresh()->status)->toBe(ProvisioningAttemptStatusEnum::FAILED)
        // `failure_metadata` is jsonb, so Postgres normalises key order; compare
        // content rather than the order the keys were written in.
        ->and($attempt->fresh()->failure_metadata)->toEqual([
            'http_status'       => 503,
            'endpoint'          => '/enroll',
            'private_token'     => '[REDACTED]',
            'provider_trace_id' => 'trace-9',
            'validation_errors' => ['course' => 'not found'],
        ]);
    expect($enrollment->fresh()->provisioning_status)->toBe(ProvisioningStatusEnum::DEGRADED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.status'))->toBe('failed');
});

it('records the learner key and the provider user id of the first Moodle purchase', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $enrollment->customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([42, 'nc0012345678']);
    $client->shouldReceive('getCourse')->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('enrollUser')->once();
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $identity = ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->sole();

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($identity->provider)->toBe('moodle')
        ->and($identity->key)->toBe('nc0012345678')
        ->and($identity->external_id)->toBe('42')
        ->and($identity->key_source)->toBe(ProviderKeySourceEnum::DERIVED)
        ->and($identity->first_seen_at)->not->toBeNull()
        ->and($identity->last_seen_at)->not->toBeNull();
});

it('reuses the recorded Moodle user id instead of finding or creating the learner again', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $enrollment->customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([42, 'nc0012345678']);
    $client->shouldReceive('getCourse')->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('findUsernameById')->once()->with(42)->andReturn('nc0012345678');
    $client->shouldReceive('enrollUser')->twice();
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $first    = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($first->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));
    $second = $attempts->queue($enrollment, ProvisioningTriggerEnum::RETRY);
    (new ProvisionEnrollmentProviderJob($second->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($second->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->count())->toBe(1)
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->value('external_id'))->toBe('42')
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data.moodle_user_id'))->toBe(42);
});

it('stops a drifted recorded learner key as manual action before any provider call', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $customer   = $enrollment->customer;
    $customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    ProviderIdentity::factory()->for($customer)->create([
        'provider'    => 'moodle',
        'key'         => 'nc9999999999',
        'external_id' => '42',
        'key_source'  => ProviderKeySourceEnum::DERIVED,
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldNotReceive('isEnabled');
    $client->shouldNotReceive('findOrCreateUser');
    $client->shouldNotReceive('enrollUser');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(
        UnrecoverableProvisioningException::class,
        __('messages.provisioning.provider_identity_drift', ['provider' => 'moodle']),
    );

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.status'))->toBe('manual_action_required')
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data'))->toBeNull();
});

it('re-creates a Moodle learner the provider no longer knows and updates the recorded id', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $customer   = $enrollment->customer;
    $customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    ProviderIdentity::factory()->for($customer)->create([
        'provider'    => 'moodle',
        'key'         => 'nc0012345678',
        'external_id' => '42',
        'key_source'  => ProviderKeySourceEnum::DERIVED,
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('findOrCreateUser')->once()->andReturn([77, 'nc0012345678']);
    $client->shouldReceive('getCourse')->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('findUsernameById')->once()->with(42)->andReturnNull();
    $client->shouldReceive('enrollUser')->once()->with(77, 321, Mockery::any(), Mockery::any(), 5);
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.moodle.data.moodle_user_id'))->toBe(77)
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->value('external_id'))->toBe('77');
});

it('records no provider identity for SpotPlayer, which issues no learner account', function (): void {
    app()->instance(SpotPlayerClientContract::class, new FakeSpotPlayerService());
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
        'details_json'    => ['spot_id' => 'SPOT-E2E-79'],
    ]);
    $orderItem  = OrderItem::factory()->create(['product_delivery_option_id' => $option->id]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $orderItem->id,
        'order_id'                   => $orderItem->order_id,
        'customer_id'                => $orderItem->order->customer_id,
        'product_delivery_option_id' => $option->id,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'provisioning_plan'          => [
            'version'   => 1,
            'providers' => [['provider' => 'spotplayer', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::SPOTPLAYER);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->exists())->toBeFalse();
});

it('reuses the identity an import already recorded for the next purchase', function (): void {
    $enrollment = moodleWindowEnrollment(30, '2026-01-01', null);
    $customer   = $enrollment->customer;
    $customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    ProviderIdentity::factory()->for($customer)->create([
        'provider'        => 'moodle',
        'idempotency_key' => 'import-user:'.$customer->id.':moodle',
        'key'             => 'nc0012345678',
        'external_id'     => '42',
        'key_source'      => ProviderKeySourceEnum::DERIVED,
        'status'          => 'succeeded',
    ]);

    $client = $this->mock(MoodleClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldNotReceive('findOrCreateUser');
    $client->shouldReceive('findUsernameById')->once()->with(42)->andReturn('nc0012345678');
    $client->shouldReceive('getCourse')->andReturn(new LmsMoodleBlockData(true, 'Course', 'https://moodle.test/course/321', false));
    $client->shouldReceive('getDefaultRoleId')->andReturn(5);
    $client->shouldReceive('enrollUser')->once()->with(42, 321, Mockery::any(), Mockery::any(), 5);
    $client->shouldReceive('getLoginPath')->andReturn('/login');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle($attempts, app(ProvisioningProviderRegistry::class), app(AccessWindowResolver::class), app(ProviderIdentityService::class));

    $identity = ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->sole();

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($identity->external_id)->toBe('42')
        ->and($identity->status)->toBe('succeeded');
});

/**
 * An LMS Eight purchase whose plan is ready and whose customer can produce the
 * derived learner key.
 */
function lmsEightJobEnrollment(): Enrollment
{
    $option = ProductDeliveryOption::factory()->create([
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
        'details_json'     => ['lms_course_id' => 88],
    ]);
    $enrollment = Enrollment::factory()->create([
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'product_delivery_option_id' => $option->id,
    ]);
    $enrollment->customer->update([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);
    $enrollment->update([
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [['provider' => 'lms_eight', 'applicable' => true, 'readiness' => 'ready']],
            'status'    => ProvisioningStatusEnum::READY->value,
        ],
    ]);

    return $enrollment->fresh();
}

it('records permanent provider rejections at the attempt seam as manual action', function (Throwable $exception): void {
    $enrollment = lmsEightJobEnrollment();
    $client     = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once()->andThrow($exception);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(UnrecoverableProvisioningException::class);

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.status'))->toBe('manual_action_required');
})->with([
    'validation'    => [new UnrecoverableProvisioningException('validation', 422, null, ['errorcode' => 'validation_failed'])],
    'source denied' => [new UnrecoverableProvisioningException('source denied', 403, null, ['errorcode' => 'source_denied'])],
]);

it('schedules a retry when the provider has a transient server failure', function (): void {
    $enrollment = lmsEightJobEnrollment();
    $client     = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once()->andThrow(
        new RecoverableProvisioningException('server error', 500, null, ['http_status' => 500]),
    );

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(RecoverableProvisioningException::class);

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::RETRY_SCHEDULED);
});

it('releases a rate-limited attempt for the advertised delay instead of failing it', function (): void {
    $enrollment = lmsEightJobEnrollment();
    $client     = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once()->andThrow(
        new RecoverableProvisioningException('rate limited', 429, null, ['retry_after' => 42]),
    );

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);
    $job      = new ProvisionEnrollmentProviderJob($attempt->id);
    $queueJob = new class
    {
        public ?int $released = null;

        public function attempts(): int
        {
            return 1;
        }

        public function release(int $delay = 0): void
        {
            $this->released = $delay;
        }
    };
    $job->job = $queueJob;

    $job->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    );

    expect($queueJob->released)->toBe(42)
        ->and($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::RETRY_SCHEDULED);
});

it('settles an exhausted provider attempt and completes a refund when there was no grant', function (): void {
    Queue::fake();
    $enrollment = lmsEightJobEnrollment();
    $attempts   = app(ProvisioningAttemptService::class);
    $attempt    = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);
    $attempts->start($attempt->id);
    $attempts->scheduleRetry($attempt);
    app(EnrollmentRevocationService::class)->begin($enrollment);

    (new ProvisionEnrollmentProviderJob($attempt->id))->failed(new RecoverableProvisioningException('Retry budget exhausted.'));

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::FAILED)
        ->and($attempt->retryable)->toBeTrue()
        ->and($enrollment->refresh()->isRevocationComplete())->toBeTrue();
});

it('keeps the revocable grant when Eight course link discovery fails', function (): void {
    $enrollment = lmsEightJobEnrollment();
    $enrollment->update(['access_start_date' => '2026-01-01', 'access_end_date' => '2026-02-01']);
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once();
    $client->shouldReceive('grantCourseAccess')->once();
    $client->shouldReceive('listActiveCourses')->once()->andThrow(new RecoverableProvisioningException('No request budget.', 429));
    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);

    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    );

    $outcome = data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight');
    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and(data_get($outcome, 'data.lms_username'))->toBe('nc0012345678')
        ->and(data_get($outcome, 'data.lms_course_id'))->toBe(88)
        ->and(data_get($outcome, 'data.course_url'))->toBeNull()
        ->and(data_get($outcome, 'window.start'))->not->toBeNull();
});

it('provisions an lms eight purchase through the attempt seam and stores its typed reference', function (): void {
    $enrollment = lmsEightJobEnrollment();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once()->with(
        'nc0012345678',
        (string) $enrollment->customer->first_name,
        (string) $enrollment->customer->last_name,
        $enrollment->customer->email,
        $enrollment->customer->phone,
        'user-create:'.$enrollment->customer_id.':v1',
        Mockery::type('string'),
    );
    $client->shouldReceive('grantCourseAccess')->once()->with(
        'nc0012345678',
        '88',
        Mockery::type(AccessWindow::class),
        Mockery::type('string'),
    );
    $client->shouldReceive('listActiveCourses')->once()->with('nc0012345678', Mockery::type('string'))
        ->andReturn([['id' => '88', 'url' => 'https://window.eight.ir/learn/88']]);

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);
    (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    );

    $fresh = $enrollment->fresh();
    $data  = data_get($fresh->provisioning_data, 'providers.lms_eight.data');

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::SUCCEEDED)
        ->and($fresh->provisioning_status)->toBe(ProvisioningStatusEnum::HEALTHY)
        ->and($data)->toMatchArray([
            'lms_username'  => 'nc0012345678',
            'lms_course_id' => 88,
            'course_url'    => 'https://window.eight.ir/learn/88',
        ])
        ->and(data_get($fresh->provisioning_data, 'providers.lms_eight.window'))->toHaveKeys(['start', 'end'])
        ->and(ProviderIdentity::query()->where('user_id', $enrollment->customer_id)->value('key'))
        ->toBe('nc0012345678');
});

it('records a missing lms eight learner profile as manual action before calling the provider', function (): void {
    $enrollment = lmsEightJobEnrollment();
    $enrollment->customer->forceFill(['civil_id' => null, 'civil_id_type' => null])->save();

    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldNotReceive('createOrSyncUser');
    $client->shouldNotReceive('grantCourseAccess');

    $attempts = app(ProvisioningAttemptService::class);
    $attempt  = $attempts->queue($enrollment, ProvisioningTriggerEnum::PAYMENT, provider: ProvisioningProviderEnum::LMS_EIGHT);

    expect(fn () => (new ProvisionEnrollmentProviderJob($attempt->id))->handle(
        $attempts,
        app(ProvisioningProviderRegistry::class),
        app(AccessWindowResolver::class),
        app(ProviderIdentityService::class),
    ))->toThrow(UnrecoverableProvisioningException::class);

    expect($attempt->refresh()->status)->toBe(ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED)
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.status'))
        ->toBe('manual_action_required');
});
