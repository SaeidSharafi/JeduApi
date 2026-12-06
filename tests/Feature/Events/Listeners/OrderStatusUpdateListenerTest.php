<?php

declare(strict_types=1);

namespace Tests\Unit\Listeners;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\System\SettingKeyEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Events\EnrollmentStatusChanged;
use App\Events\OrderStatusUpdatedEvent;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Listeners\OrderStatusUpdateListener;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductDeliveryOption;
use App\Models\Setting;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\ProvisioningPlanResolver;
use App\Services\Fakes\FakeLmsEightService;
use App\Services\Provisioning\ProviderIdentityService;
use App\Services\Provisioning\ProvisioningAttemptService;
use App\Services\Provisioning\ProvisioningProviderRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

describe('OrderStatusUpdateListener', function (): void {

    beforeEach(function (): void {
        Setting::setValue(SettingKeyEnum::SPOT_PLAYER, [
            'enabled' => true, 'endpoint' => 'https://spot.test', 'api_key' => 'spot-key',
        ], 'json', 'integrations');
        Setting::setValue(SettingKeyEnum::MOODLE, [
            'enabled' => true, 'base_url' => 'https://moodle.test', 'token' => 'moodle-key', 'auth_userkey_token' => 'moodle-login-key',
        ], 'json', 'integrations');
        Queue::fake([
            ProvisionEnrollmentProviderJob::class,
        ]);
    });

    it('dispatches provisioning jobs based on delivery method', function (): void {
        Event::fake([
            EnrollmentStatusChanged::class,
        ]);
        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);
        Payment::factory()->for($order)->create(['status' => 'completed']);

        $inPersonItem = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create(['delivery_method' => DeliveryMethodEnum::IN_PERSON])->id,
        ]);
        $inPersonItem->productDeliveryOption()->update([
            'details_json' => ['ims_course_code' => 'IMS-IN-PERSON'],
        ]);
        Enrollment::factory()->for($inPersonItem)->create();

        $moodleItem = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
                    'details_json'    => [
                        'moodle_course_id' => 123,
                        'ims_course_code'  => 'IMS-MOODLE',
                    ],
                ])->id,
        ]);
        Enrollment::factory()->for($moodleItem)->create();

        $spotplayerItem = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
                    'details_json'    => [
                        'spot_id'         => 'SPOT-1',
                        'ims_course_code' => 'IMS-SPOT',
                    ],
                ])->id,
        ]);
        Enrollment::factory()->for($spotplayerItem)->create();

        $downloadItem = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::DIRECT_DOWNLOAD,
                    'details_json'    => ['ims_course_code' => 'IMS-DOWNLOAD'],
                ])->id,
        ]);
        Enrollment::factory()->for($downloadItem)->create();

        $seminarItem = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
                    'details_json'    => [
                        'nili_room_id'    => 'NILI-ROOM-1',
                        'ims_course_code' => 'IMS-BBB',
                    ],
                ])->id,
        ]);
        Enrollment::factory()->for($seminarItem)->create();

        OrderItem::factory()->for($order)->create();
        $event = new OrderStatusUpdatedEvent($order);

        (new OrderStatusUpdateListener(app(ProvisioningPlanResolver::class), app(ProvisioningAttemptService::class)))->handle($event);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 7);
    });

    it('dispatches no provider job for a Niliroom-only seminar', function (): void {
        Event::fake([
            EnrollmentStatusChanged::class,
        ]);
        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);
        Payment::factory()->for($order)->create(['status' => 'completed']);

        $item = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
                    'details_json'    => ['nili_room_id' => 'NILI-ROOM-1'],
                ])->id,
        ]);
        Enrollment::factory()->for($item)->create();

        (new OrderStatusUpdateListener(app(ProvisioningPlanResolver::class), app(ProvisioningAttemptService::class)))
            ->handle(new OrderStatusUpdatedEvent($order));

        Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    });

    it('handles an order with no items gracefully', function (): void {
        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);

        $event = new OrderStatusUpdatedEvent($order);
        (new OrderStatusUpdateListener(app(ProvisioningPlanResolver::class), app(ProvisioningAttemptService::class)))->handle($event);

        $this->assertTrue(true);
    });

    it('returns early if the order is missing from the payment', function (): void {

        $order = new Order(); // A fake payment object in memory without a real order
        $event = new OrderStatusUpdatedEvent($order);

        (new OrderStatusUpdateListener(app(ProvisioningPlanResolver::class), app(ProvisioningAttemptService::class)))->handle($event);

        $this->assertTrue(true);
    });

    it('dispatches the generic provider job when moodle_quiz_course_id is set on non-Moodle delivery', function (): void {
        Event::fake([
            EnrollmentStatusChanged::class,
        ]);

        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);
        Payment::factory()->for($order)->create(['status' => 'completed']);

        $item = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method' => DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
                    'details_json'    => [
                        'spot_id'               => 'SPOT-QUIZ',
                        'moodle_quiz_course_id' => 999,
                    ],
                ])->id,
        ]);
        Enrollment::factory()->for($item)->create();

        $event = new OrderStatusUpdatedEvent($order);
        (new OrderStatusUpdateListener(app(ProvisioningPlanResolver::class), app(ProvisioningAttemptService::class)))->handle($event);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 2);
    });

    it('provisions lms eight from the completed-order path and grants the course', function (): void {
        Event::fake([
            EnrollmentStatusChanged::class,
        ]);
        Setting::setValue(SettingKeyEnum::LMS_EIGHT, [
            'enabled'  => true,
            'base_url' => 'https://apiwindow.eight.ir/api/shop/v1',
            'api_key'  => 'test-key',
            'origin'   => 'https://api.eight.ir',
            'timeout'  => 15,
        ], 'json', 'integrations');
        $fake = new FakeLmsEightService();
        app()->instance(LmsEightClientContract::class, $fake);

        $order = Order::factory()->create(['status' => OrderStatusEnum::COMPLETED]);
        Payment::factory()->for($order)->create(['status' => 'completed']);
        $order->customer->forceFill([
            'civil_id'      => '0012345678',
            'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
        ])->save();

        $item = OrderItem::factory()->for($order)->create([
            'product_delivery_option_id' => ProductDeliveryOption::factory()
                ->create([
                    'delivery_method'  => DeliveryMethodEnum::LMS_EIGHT,
                    'fulfillment_type' => fulfillmentTypeFor(DeliveryMethodEnum::LMS_EIGHT),
                    'details_json'     => ['lms_course_id' => 88],
                ])->id,
        ]);
        $enrollment = Enrollment::factory()->for($item)->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'access_start_date' => '2026-01-01',
            'access_end_date'   => null,
        ]);

        (new OrderStatusUpdateListener(
            app(ProvisioningPlanResolver::class),
            app(ProvisioningAttemptService::class),
        ))->handle(new OrderStatusUpdatedEvent($order));

        // Run the job the listener dispatched, as the queue worker would.
        $job = Queue::pushed(ProvisionEnrollmentProviderJob::class)->sole();
        $job->handle(
            app(ProvisioningAttemptService::class),
            app(ProvisioningProviderRegistry::class),
            app(AccessWindowResolver::class),
            app(ProviderIdentityService::class),
        );

        $enrollment->refresh();
        $username = data_get($enrollment->provisioning_data, 'providers.lms_eight.data.lms_username');

        expect(data_get($enrollment->provisioning_data, 'providers.lms_eight.status'))->toBe('success')
            ->and($username)->not->toBeNull()
            ->and($fake->listActiveCourses((string) $username, 'verify'))->toHaveCount(1)
            ->and($fake->listActiveCourses((string) $username, 'verify')[0]['id'])->toBe('88');
    });
});
