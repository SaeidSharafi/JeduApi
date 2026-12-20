<?php

declare(strict_types=1);

use App\Actions\Shop\Student\ListStudentEnrollmentsAction;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Jobs\Provisioning\SyncMoodleProgressJob;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(ListStudentEnrollmentsAction::class);

beforeEach(function (): void {
    $this->customer();
});

/** @param array<string, mixed> $course */
function createHistoricalCourseEnrollment(User $user, array $course = [], array $enrollmentAttributes = []): Enrollment
{
    $snapshot = array_replace([
        'name'              => 'Legacy Moodle Course',
        'short_name'        => 'Legacy Moodle',
        'delivery_method'   => DeliveryMethodEnum::LMS_MOODLE->value,
        'fulfillment_type'  => FulfillmentTypeEnum::ONLINE_SERVICE->value,
        'price'             => 4200,
        'details_json'      => ['moodle_course_id' => 991, 'ims_course_code' => 'LEGACY-IMS-1'],
        'legacy_product_id' => 774,
        'uuid'              => 'legacy-course-uuid-0001',
    ], $course);
    $order = Order::factory()->create([
        'customer_id'            => $user->id,
        'customer_email'         => $user->email,
        'customer_phone'         => $user->phone,
        'customer_first_name'    => $user->first_name,
        'customer_last_name'     => $user->last_name,
        'customer_snapshot_json' => $user->toArray(),
    ]);
    $item = OrderItem::factory()->create([
        'order_id'                   => $order->id,
        'product_delivery_option_id' => null,
        'name'                       => $snapshot['name'],
        'sku'                        => 'legacy-course-774',
        'product_data_snapshot_json' => ['historical_course' => $snapshot],
    ]);

    return Enrollment::factory()->create(array_merge([
        'order_id'                   => $order->id,
        'order_item_id'              => $item->id,
        'customer_id'                => $user->id,
        'product_delivery_option_id' => null,
        'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
        'access_start_date'          => today()->subDay(),
        'access_end_date'            => null,
        'provisioning_data'          => [],
    ], $enrollmentAttributes));
}

it('lists historical courses by snapshot name and keeps them scoped to their owner', function (): void {
    $historical = createHistoricalCourseEnrollment($this->user);
    createHistoricalCourseEnrollment($this->user, [
        'name'             => 'Legacy Offline Course',
        'fulfillment_type' => FulfillmentTypeEnum::OFFLINE_SERVICE->value,
        'uuid'             => 'legacy-course-uuid-0002',
    ]);
    $other = User::factory()->create();
    createHistoricalCourseEnrollment($other);

    $this->getJson(route('api.v1.shop.student.courses.index', ['filter' => ['name' => 'Legacy Moodle']]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.uuid', $historical->uuid)
        ->assertJsonPath('data.data.0.product.name', 'Legacy Moodle Course');

    $this->getJson(route('api.v1.shop.student.courses.index', ['filter' => ['name' => 'not a match']]))
        ->assertOk()
        ->assertJsonCount(0, 'data.data');

    $this->getJson(route('api.v1.shop.student.courses.index', [
        'filter' => ['fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE->value],
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.uuid', $historical->uuid);
});

it('shows the historical course snapshot to its owner but not to another student', function (): void {
    $historical = createHistoricalCourseEnrollment($this->user);
    Queue::fake();

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $historical->uuid]))
        ->assertOk()
        ->assertJsonPath('data.uuid', $historical->uuid)
        ->assertJsonPath('data.product.name', 'Legacy Moodle Course')
        ->assertJsonPath('data.product.short_name', 'Legacy Moodle')
        ->assertJsonPath('data.product.price', 4200)
        ->assertJsonPath('data.product.delivery_method.value', DeliveryMethodEnum::LMS_MOODLE->value)
        ->assertJsonPath('data.delivery_access.type', DeliveryMethodEnum::LMS_MOODLE->value)
        ->assertJsonPath('data.delivery_access.course_url', null)
        ->assertJsonPath('data.survey_block.state', 'not_required')
        ->assertJsonPath('data.survey_block.url', null)
        ->assertJsonCount(0, 'data.files');
    Queue::assertNotPushed(SyncMoodleProgressJob::class);

    $this->customer();
    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $historical->uuid]))
        ->assertNotFound()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_found')]);
});

it('does not expose fabricated provider access or live provider entry for a historical course', function (): void {
    $historical = createHistoricalCourseEnrollment($this->user, [
        'details_json' => [
            'moodle_course_id' => 991,
            'ims_course_code'  => 'LEGACY-IMS-1',
            'spot_id'          => 'legacy-spot-id',
        ],
    ]);

    $response = $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $historical->uuid]))
        ->assertOk();

    expect($response->json('data.delivery_access.course_url'))->toBeNull()
        ->and($response->json('data.delivery_access.is_ready'))->toBeFalse()
        ->and($response->json('data.delivery_access.license_key'))->toBeNull()
        ->and($response->json('data.delivery_access.player_url'))->toBeNull();

    $this->postJson(route('api.v1.shop.student.courses.moodle.sso', ['enrollment' => $historical->uuid]))
        ->assertUnprocessable();
});

it('projects normalized historical SpotPlayer data only during effective access', function (): void {
    $historical = createHistoricalCourseEnrollment($this->user, [
        'delivery_method' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER->value,
        'details_json'    => ['spot_id' => 'legacy-spot-id'],
    ], [
        'provisioning_data' => ['providers' => ['spotplayer' => [
            'status' => 'success',
            'data'   => [
                'license_id' => 'historical-license-id',
                'player_url' => 'https://dl.spotplayer.ir/0123456789abcdef01234567/segment/',
            ],
        ]]],
    ]);

    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $historical->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', true)
        ->assertJsonPath('data.delivery_access.license_key', null)
        ->assertJsonPath('data.delivery_access.player_url', 'https://dl.spotplayer.ir/0123456789abcdef01234567/segment/');

    $this->getJson(route('api.v1.shop.student.courses.index'))
        ->assertOk()
        ->assertJsonMissingPath('data.data.0.provisioning_data.providers.spotplayer.data.player_url')
        ->assertJsonMissingPath('data.data.0.provisioning_data.providers.spotplayer.data.license_id')
        ->assertJsonMissingPath('data.data.0.provisioning_data.providers.spotplayer.data.license_key');

    $historical->update(['enrollment_status' => EnrollmentStatusEnum::SUSPENDED]);
    $this->getJson(route('api.v1.shop.student.courses.show', ['enrollment' => $historical->uuid]))
        ->assertOk()
        ->assertJsonPath('data.delivery_access.is_ready', false)
        ->assertJsonPath('data.delivery_access.player_url', null);
});
