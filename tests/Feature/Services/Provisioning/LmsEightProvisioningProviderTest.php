<?php

declare(strict_types=1);

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProductDeliveryOption;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\Providers\LmsEightProvisioningProvider;
use Carbon\CarbonImmutable;
use Mockery\MockInterface;

mutates(LmsEightProvisioningProvider::class);

/**
 * The enrollment carries an LMS Eight delivery option with its course id and a
 * customer whose civil id derives a learner username. It is written quietly so
 * the plan resolver never runs against the mocked client.
 */
function lmsEightProviderEnrollment(): Enrollment
{
    $option = ProductDeliveryOption::factory()->create([
        'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
        'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
        'details_json'     => ['lms_course_id' => 88],
    ]);

    $enrollment = Enrollment::factory()->create([
        'enrollment_status' => App\Enums\EnrollmentStatusEnum::ACTIVE,
    ]);
    $enrollment->forceFill(['product_delivery_option_id' => $option->id])->saveQuietly();
    $enrollment->customer->forceFill([
        'civil_id'      => '0012345678',
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ])->save();

    return $enrollment->fresh(['customer', 'productDeliveryOption']);
}

function lmsEightWindow(): AccessWindow
{
    return new AccessWindow(
        CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        CarbonImmutable::parse('2026-02-01T23:59:59Z'),
    );
}

it('fails as unrecoverable while the provider is disabled', function (): void {
    $enrollment = lmsEightProviderEnrollment();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->once()->andReturnFalse();

    expect(fn (): mixed => (new LmsEightProvisioningProvider($client))->provision($enrollment, lmsEightWindow()))
        ->toThrow(UnrecoverableProvisioningException::class, 'LMS Eight provider is disabled.');
});

it('fails as unrecoverable when the delivery option has no course id', function (): void {
    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    // The Enrollment's creating observer resolves the plan, which asks the
    // bound contract for readiness before this test reaches the adapter.
    $client->shouldReceive('isReady')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldNotReceive('createOrSyncUser');

    $enrollment = lmsEightProviderEnrollment();
    $enrollment->productDeliveryOption->forceFill(['details_json' => []])->save();
    $enrollment->setRelation('productDeliveryOption', $enrollment->productDeliveryOption->fresh());

    expect(fn (): mixed => (new LmsEightProvisioningProvider($client))->provision($enrollment, lmsEightWindow()))
        ->toThrow(
            UnrecoverableProvisioningException::class,
            __('messages.provisioning.lms_eight_course_id_missing'),
        );
});

it('syncs the learner, grants the window and stores the course url the provider lists', function (): void {
    $enrollment = lmsEightProviderEnrollment();
    $window     = lmsEightWindow();

    /** @var LmsEightClientContract&MockInterface $client */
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
        'attempt-correlation',
    );
    $client->shouldReceive('grantCourseAccess')->once()->with(
        'nc0012345678',
        '88',
        Mockery::on(fn (AccessWindow $value): bool => $value->startTimestamp() === $window->startTimestamp()
            && $value->endTimestamp()                                          === $window->endTimestamp()),
        'attempt-correlation',
    );
    $client->shouldReceive('listActiveCourses')->once()->with('nc0012345678', 'attempt-correlation')->andReturn([
        ['id' => '1', 'url' => 'https://window.eight.ir/learn/1'],
        ['id' => '88', 'url' => 'https://window.eight.ir/learn/88'],
    ]);

    $reference = (new LmsEightProvisioningProvider($client))
        ->provision($enrollment, $window, null, 'attempt-correlation');

    expect($reference)->toBeInstanceOf(LmsEightProvisioningReference::class)
        ->and($reference->toArray())->toMatchArray([
            'lms_username'  => 'nc0012345678',
            'lms_course_id' => 88,
            'course_url'    => 'https://window.eight.ir/learn/88',
        ])
        ->and($reference->provisioned_at)->toBeString();
});

it('accepts a course slug and stores the provider numeric id it resolves to', function (): void {
    $enrollment = lmsEightProviderEnrollment();
    $enrollment->productDeliveryOption->forceFill(['details_json' => ['lms_course_id' => 'test-provisioning']])->save();
    $enrollment->setRelation('productDeliveryOption', $enrollment->productDeliveryOption->fresh());
    $window = lmsEightWindow();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('createOrSyncUser')->once();
    $client->shouldReceive('grantCourseAccess')->once()->with(
        'nc0012345678',
        'test-provisioning',
        Mockery::any(),
        'attempt-correlation',
    );
    $client->shouldReceive('listActiveCourses')->once()->andReturn([
        ['id' => '31', 'slug' => 'test-provisioning', 'url' => 'https://window.eight.ir/learn/test-provisioning'],
    ]);

    $reference = (new LmsEightProvisioningProvider($client))
        ->provision($enrollment, $window, null, 'attempt-correlation');

    expect($reference->toArray())->toMatchArray([
        'lms_course_id' => 31,
        'course_url'    => 'https://window.eight.ir/learn/test-provisioning',
    ]);
});

it('revokes access through the provider and keeps the local reference intact', function (): void {
    $enrollment = lmsEightProviderEnrollment();
    $enrollment->forceFill(['provisioning_data' => ['providers' => ['lms_eight' => [
        'status' => 'success',
        'data'   => [
            'lms_username'   => 'nc0012345678',
            'lms_course_id'  => 88,
            'course_url'     => 'https://window.eight.ir/learn/88',
            'provisioned_at' => '2026-01-01T00:00:00+00:00',
        ],
    ]]]])->saveQuietly();
    $enrollment->refresh();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('revokeCourseAccess')->once()->with('nc0012345678', '88', 'attempt-correlation');

    $result = (new LmsEightProvisioningProvider($client))->revoke($enrollment, 'attempt-correlation');

    expect($result)->toMatchArray(['lms_username' => 'nc0012345678', 'lms_course_id' => 88])
        ->and($result['revoked_at'])->toBeString()
        ->and(data_get($enrollment->fresh()->provisioning_data, 'providers.lms_eight.data.course_url'))
        ->toBe('https://window.eight.ir/learn/88');
});

function reconciledLmsEightEnrollment(): Enrollment
{
    $enrollment = lmsEightProviderEnrollment();
    $enrollment->forceFill(['provisioning_data' => ['providers' => ['lms_eight' => [
        'status' => 'success',
        'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
    ]]]])->saveQuietly();
    $enrollment->refresh();

    return $enrollment;
}

it('re-grants the new window on an active reconciliation', function (): void {
    $enrollment = reconciledLmsEightEnrollment();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('grantCourseAccess')->once()->with('nc0012345678', '88', Mockery::any(), 'attempt-correlation');

    $reference = (new LmsEightProvisioningProvider($client))->reconcileAccess(
        $enrollment,
        ['requested_status' => 'active'],
        lmsEightWindow(),
        'attempt-correlation',
    );

    expect($reference)->toBeInstanceOf(LmsEightProvisioningReference::class);
});

it('revokes on a reconciled removal status', function (string $status): void {
    $enrollment = reconciledLmsEightEnrollment();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');
    $client->shouldReceive('revokeCourseAccess')->once()->with('nc0012345678', '88', 'attempt-correlation');

    $reference = (new LmsEightProvisioningProvider($client))->reconcileAccess(
        $enrollment,
        ['requested_status' => $status],
        lmsEightWindow(),
        'attempt-correlation',
    );

    expect($reference)->toBeInstanceOf(LmsEightProvisioningReference::class);
})->with(['suspended', 'expired', 'cancelled']);

it('rejects an unsupported reconciliation status', function (): void {
    $enrollment = lmsEightProviderEnrollment();
    $enrollment->forceFill(['provisioning_data' => ['providers' => ['lms_eight' => [
        'status' => 'success',
        'data'   => ['lms_username' => 'nc0012345678', 'lms_course_id' => 88],
    ]]]])->saveQuietly();
    $enrollment->refresh();

    /** @var LmsEightClientContract&MockInterface $client */
    $client = $this->mock(LmsEightClientContract::class);
    $client->shouldReceive('isEnabled')->andReturnTrue();
    $client->shouldReceive('assertConfigured');

    expect(fn (): mixed => (new LmsEightProvisioningProvider($client))->reconcileAccess(
        $enrollment,
        ['requested_status' => 'awaiting_payment'],
        lmsEightWindow(),
    ))->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.reconciliation_not_supported'));
});

it('reads the learner identity from the stored username reference', function (): void {
    $enrollment = lmsEightProviderEnrollment();
    $reference  = new LmsEightProvisioningReference(
        lms_username: 'nc0012345678',
        lms_course_id: 88,
    );

    $identity = (new LmsEightProvisioningProvider($this->mock(LmsEightClientContract::class)))
        ->identityFromReference($enrollment, $reference);

    expect($identity->key)->toBe('nc0012345678')
        ->and($identity->externalId)->toBeNull();
});
