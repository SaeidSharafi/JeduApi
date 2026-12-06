<?php

declare(strict_types=1);

use App\Enums\EnrollmentStatusEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\ProductDeliveryOption;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Traits\AuthTestTrait;

uses(AuthTestTrait::class);

describe('RetryProvisioningController', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('dispatches degraded failed provider', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

        $pdo = ProductDeliveryOption::factory()->create([
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
        ]);

        $enrollment = Enrollment::factory()->create([
            'product_delivery_option_id' => $pdo->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan'          => ['version' => 1, 'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']]],
            'provisioning_status'        => 'degraded',
            'provisioning_data'          => [
                'providers' => [
                    'moodle' => ['status' => 'failed', 'error' => 'Connection timeout'],
                ],
            ],
        ]);

        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        $response->assertOk()
            ->assertJsonPath('data.message', 'Retry dispatched for 1 provider(s)')
            ->assertJsonPath('data.providers', ['moodle']);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class);
    });

    it('returns 422 when no failed providers found', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'provisioning_data' => [
                'providers' => [
                    'moodle' => ['status' => 'success'],
                ],
            ],
        ]);

        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['provisioning_data']);
    });

    it('can retry multiple failed providers', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

        $pdo = ProductDeliveryOption::factory()->create([
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
            'details_json'    => ['ims_course_code' => 'IMS_COURSE_123'],
        ]);

        $enrollment = Enrollment::factory()->create([
            'product_delivery_option_id' => $pdo->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan'          => ['version' => 1, 'providers' => [
                ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'],
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ]],
            'provisioning_data' => [
                'providers' => [
                    'ims'    => ['status' => 'failed'],
                    'moodle' => ['status' => 'failed'],
                ],
            ],
        ]);

        Payment::factory()->create([
            'order_id' => $enrollment->order_id,
            'status'   => PaymentStatusEnum::COMPLETED,
        ]);

        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        $response->assertOk()
            ->assertJsonPath('data.message', 'Retry dispatched for 2 provider(s)')
            ->assertJsonPath('data.providers', ['ims', 'moodle']);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 2);
    });

    it('works with pending provisioning status', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);

        $pdo = ProductDeliveryOption::factory()->create([
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
        ]);

        $enrollment = Enrollment::factory()->create([
            'product_delivery_option_id' => $pdo->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan'          => ['version' => 1, 'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']]],
            'provisioning_status'        => 'degraded',
            'provisioning_data'          => [
                'providers' => [
                    'moodle' => ['status' => 'failed'],
                ],
            ],
        ]);

        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        $response->assertOk();

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class);
    });

    it('cannot retry provisioning without permissions', function (): void {
        $this->unauthorized_user();

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'provisioning_data' => [
                'providers' => [
                    'moodle' => ['status' => 'failed'],
                ],
            ],
        ]);

        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        $response->assertForbidden();
    });

    it('retries only the requested failed provider', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $pdo = ProductDeliveryOption::factory()->create([
            'delivery_method' => DeliveryMethodEnum::LMS_MOODLE,
            'details_json'    => ['ims_course_code' => 'IMS-123'],
        ]);
        $enrollment = Enrollment::factory()->create([
            'product_delivery_option_id' => $pdo->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan'          => ['version' => 1, 'providers' => [
                ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'],
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ]],
            'provisioning_data' => ['providers' => [
                'ims'    => ['status' => 'failed'],
                'moodle' => ['status' => 'failed'],
            ]],
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning.provider', [
            'enrollment' => $enrollment->id,
            'provider'   => 'moodle',
        ]))
            ->assertOk()
            ->assertJsonPath('data.providers', ['moodle']);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 1);
    });

    it('retries the requested lms eight provider through the provider route', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $pdo = ProductDeliveryOption::factory()->create([
            'delivery_method' => DeliveryMethodEnum::LMS_EIGHT,
            'details_json'    => ['lms_course_id' => 88],
        ]);
        $enrollment = Enrollment::factory()->create([
            'product_delivery_option_id' => $pdo->id,
            'enrollment_status'          => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan'          => ['version' => 1, 'providers' => [
                ['provider' => 'lms_eight', 'applicable' => true, 'readiness' => 'ready'],
            ]],
            'provisioning_data' => ['providers' => [
                'lms_eight' => ['status' => 'failed'],
            ]],
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning.provider', [
            'enrollment' => $enrollment->id,
            'provider'   => 'lms_eight',
        ]))
            ->assertOk()
            ->assertJsonPath('data.providers', ['lms_eight']);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 1);
    });

    it('dispatches only the requested provider for null snapshot', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'],
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ], 'status' => 'ready', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => null,
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning.provider', [
            'enrollment' => $enrollment->id,
            'provider'   => 'moodle',
        ]))
            ->assertOk()
            ->assertJsonPath('data.providers', ['moodle']);

        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 1);
    });

    it('summary retryable agrees with unqualified retry endpoint', function (mixed $snapshot, array $planned, string $aggregateStatus, bool $expected, array $expectedProviders): void {
        $this->authorized_user([
            PermissionEnum::ENROLLMENT_RETRY_PROVISION->value,
            PermissionEnum::ENROLLMENT_VIEW->value,
            PermissionEnum::ENROLLMENT_VIEW_ANY->value,
        ]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => array_map(
                fn (string $provider): array => ['provider' => $provider, 'applicable' => true, 'readiness' => 'ready'],
                $planned,
            ), 'status' => 'healthy', 'resolved_at' => now()->toISOString()],
            'provisioning_status' => $aggregateStatus,
            'provisioning_data'   => $snapshot,
        ]);
        $summary = $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $enrollment->id]))
            ->assertOk()->json('data.provisioning_summary');
        $response = $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]));

        expect($summary['retryable'])->toBe($expected)
            ->and($summary['retryable_providers'])->toBe($expectedProviders);
        $response->assertStatus($expected ? 200 : 422);
        if ($expected) {
            $response->assertJsonPath('data.providers', $expectedProviders);
        }
    })->with([
        'null planned'     => [null, ['moodle'], 'healthy', true, ['moodle']],
        'null empty'       => [null, [], 'healthy', false, []],
        'failed matched'   => [['providers' => ['moodle' => ['status' => 'failed']]], ['moodle'], 'healthy', true, ['moodle']],
        'failed unmatched' => [['providers' => ['moodle' => ['status' => 'failed']]], [], 'degraded', false, []],
        'no failures'      => [['providers' => ['moodle' => ['status' => 'success']]], ['moodle'], 'in_progress', false, []],
    ]);

    it('dispatches initial planned providers for null snapshot', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ], 'status' => 'ready', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => null,
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]))
            ->assertOk()->assertJsonPath('data.providers', ['moodle']);
        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 1);
    });

    it('rejects null snapshot with empty resolved plan', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [], 'status' => 'healthy', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => null,
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['provisioning_data']);
        Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    });

    it('returns 200 for planned failed snapshot provider without an attempt row', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ], 'status' => 'ready', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => ['providers' => ['moodle' => ['status' => 'failed']]],
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]))
            ->assertOk()->assertJsonPath('data.providers', ['moodle']);
        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, 1);
    });

    it('rejects failed snapshot keys absent from plan', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [], 'status' => 'healthy', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => ['providers' => ['moodle' => ['status' => 'failed']]],
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['provisioning_data']);
        Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    });

    it('rejects healthy and in-progress snapshots with no dispatchable providers', function (string $status): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create();
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ], 'status' => 'ready', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => ['providers' => ['moodle' => ['status' => $status]]],
        ]);

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning', ['enrollment' => $enrollment->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['provisioning_data']);
        Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    })->with(['healthy' => 'success', 'in progress' => 'pending']);

    it('returns 422 and leaves provisioning unchanged when the selected provider is not failed', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ]],
            'provisioning_data' => ['providers' => [
                'moodle' => ['status' => 'success'],
            ]],
        ]);
        $before = $enrollment->provisioning_data;

        $this->postJson(route('api.v1.admin.enrollments.retry-provisioning.provider', [
            'enrollment' => $enrollment->id,
            'provider'   => 'moodle',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['provider']);

        expect($enrollment->fresh()->provisioning_data)->toEqual($before);
        Queue::assertNotPushed(ProvisionEnrollmentProviderJob::class);
    });
});
