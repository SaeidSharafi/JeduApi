<?php

declare(strict_types=1);

use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProvisioningAttemptStatusEnum;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Jobs\Provisioning\RevokeEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Models\ProvisioningAttempt;
use App\Models\User;
use App\Services\Provisioning\EnrollmentRevocationService;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Traits\AuthTestTrait;

mutates(App\Data\Admin\Product\ProductIdentityData::class);

uses(AuthTestTrait::class);

describe('EnrollmentController', function (): void {
    it('can list enrollments with permissions', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        Enrollment::factory()->count(3)->create();

        $response = $this->getJson(route('api.v1.admin.enrollments.index'));

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'data' => [
                        '*' => ['id', 'enrollment_status', 'customer', 'order', 'provisioning_summary'],
                    ],
                ],
            ]);
    });

    it('includes dispatchable retry fields in list and detail summaries', function (): void {
        $this->authorized_user([
            PermissionEnum::ENROLLMENT_VIEW_ANY->value,
            PermissionEnum::ENROLLMENT_VIEW->value,
        ]);
        $retryable = Enrollment::factory()->create();
        $retryable->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [
                ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
                ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'],
            ], 'status' => 'ready', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => null,
        ]);
        $notRetryable = Enrollment::factory()->create();
        $notRetryable->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [], 'status' => 'healthy', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => null,
        ]);
        $list                = $this->getJson(route('api.v1.admin.enrollments.index'))->assertOk()->json('data.data');
        $retryableSummary    = collect($list)->firstWhere('id', $retryable->id)['provisioning_summary'];
        $notRetryableSummary = collect($list)->firstWhere('id', $notRetryable->id)['provisioning_summary'];
        expect($retryableSummary['retryable'])->toBeTrue()
            ->and($retryableSummary['retryable_providers'])->toBe(['ims', 'moodle'])
            ->and($notRetryableSummary['retryable'])->toBeFalse()
            ->and($notRetryableSummary['retryable_providers'])->toBe([]);

        $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $retryable->id]))
            ->assertOk()
            ->assertJsonPath('data.provisioning_summary.retryable', true)
            ->assertJsonPath('data.provisioning_summary.retryable_providers', ['ims', 'moodle']);
    });

    it('can filter enrollments by status', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
        Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::CANCELLED]);

        $response = $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[enrollment_status]' => EnrollmentStatusEnum::ACTIVE->value,
        ]));

        $response->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.enrollment_status.value', EnrollmentStatusEnum::ACTIVE->value);
    });

    it('can filter enrollments by customer_id', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        $customer1 = User::factory()->create();
        $customer2 = User::factory()->create();

        Enrollment::factory()->create(['customer_id' => $customer1->id]);
        Enrollment::factory()->create(['customer_id' => $customer2->id]);

        $response = $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[customer_id]' => $customer1->id,
        ]));

        $response->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.customer.id', $customer1->id);
    });

    it('can filter enrollments by order_id', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        $enrollment1 = Enrollment::factory()->create();
        $enrollment2 = Enrollment::factory()->create();

        $response = $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[order_id]' => $enrollment1->order_id,
        ]));

        $response->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.order.id', $enrollment1->order_id);
    });

    it('can sort enrollments by created_at ascending', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        $enrollment1 = Enrollment::factory()->create(['created_at' => now()->subDays(2)]);
        $enrollment2 = Enrollment::factory()->create(['created_at' => now()->subDay()]);

        $response = $this->getJson(route('api.v1.admin.enrollments.index', ['sort' => 'created_at']));

        $response->assertOk()
            ->assertJsonPath('data.data.0.id', $enrollment1->id)
            ->assertJsonPath('data.data.1.id', $enrollment2->id);
    });

    it('can sort enrollments by created_at descending by default', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        $enrollment1 = Enrollment::factory()->create(['created_at' => now()->subDays(2)]);
        $enrollment2 = Enrollment::factory()->create(['created_at' => now()->subDay()]);

        $response = $this->getJson(route('api.v1.admin.enrollments.index'));

        $response->assertOk()
            ->assertJsonPath('data.data.0.id', $enrollment2->id)
            ->assertJsonPath('data.data.1.id', $enrollment1->id);
    });

    it('can filter enrollments by revocation status and exposes it with a translated label', function (): void {
        $this->authorized_user([
            PermissionEnum::ENROLLMENT_VIEW_ANY->value,
            PermissionEnum::ENROLLMENT_VIEW->value,
        ]);

        $plain = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        ]);
        $revoking = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::SUSPENDED,
            'revocation_status' => EnrollmentRevocationStatusEnum::PENDING,
        ]);
        Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::SUSPENDED,
            'revocation_status' => EnrollmentRevocationStatusEnum::MANUAL_ACTION_REQUIRED,
        ]);

        // The list carries the nullable status, so a revocation work queue can be built.
        $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[revocation_status]' => EnrollmentRevocationStatusEnum::PENDING->value,
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $revoking->id)
            ->assertJsonPath('data.data.0.revocation_status.value', EnrollmentRevocationStatusEnum::PENDING->value)
            ->assertJsonPath('data.data.0.revocation_status.label', 'Revocation Pending');

        $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[enrollment_status]' => EnrollmentStatusEnum::ACTIVE->value,
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $plain->id)
            ->assertJsonPath('data.data.0.revocation_status', null);

        // Detail exposes the same field, and revocation states map to real labels.
        $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $revoking->id]))
            ->assertOk()
            ->assertJsonPath('data.revocation_status.value', EnrollmentRevocationStatusEnum::PENDING->value)
            ->assertJsonPath('data.revocation_status.label', 'Revocation Pending');

        expect(__('enums.EnrollmentRevocationStatusEnum.manual_action_required'))->toBe('Manual Revocation Required')
            ->and(__('enums.EnrollmentRevocationStatusEnum.revoked'))->toBe('Access Revoked');

        // The work-queue form: several outstanding revocation states in one request.
        $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter' => [
                'revocation_status' => [
                    EnrollmentRevocationStatusEnum::PENDING->value,
                    EnrollmentRevocationStatusEnum::MANUAL_ACTION_REQUIRED->value,
                ],
            ],
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    });

    it('can show single enrollment with permissions', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW->value]);

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'notes'             => 'Test enrollment notes',
        ]);

        $response = $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $enrollment->id]));

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'uuid', 'enrollment_status', 'customer', 'order',
                    'productDeliveryOption', 'notes', 'created_at', 'provisioning_summary',
                ],
            ])
            ->assertJsonPath('data.uuid', $enrollment->uuid)
            ->assertJsonPath('data.enrollment_status.value', EnrollmentStatusEnum::ACTIVE->value);
    });

    it('can update enrollment with permissions', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_UPDATE->value]);

        $enrollment = Enrollment::factory()->create([
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Old notes',
        ]);

        $updateData = [
            'access_start_date' => '1404-10-11',
            'access_end_date'   => '1405-10-10',
            'notes'             => 'Updated notes',
        ];

        $response = $this->putJson(route('api.v1.admin.enrollments.update', ['enrollment' => $enrollment->id]), $updateData);

        $response->assertOk()
            ->assertJsonPath('data.access_start_date', '1404-10-11')
            ->assertJsonPath('data.access_end_date', '1405-10-10')
            ->assertJsonPath('data.notes', 'Updated notes');

        $this->assertDatabaseHas('enrollments', [
            'id'                => $enrollment->id,
            'access_start_date' => '2026-01-01',
            'access_end_date'   => '2026-12-31',
            'notes'             => 'Updated notes',
        ]);
    });

    it('records the supplied reason when staff update enrollment notes', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_UPDATE->value]);
        $enrollment = Enrollment::factory()->create([
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
            'notes'             => 'Existing notes',
        ]);

        $response = $this->putJson(route('api.v1.admin.enrollments.update', ['enrollment' => $enrollment->id]), [
            'access_start_date' => '1403-10-12',
            'access_end_date'   => '1404-10-10',
            'notes'             => 'Existing notes',
            'reason'            => 'Customer requested an extension.',
        ])->assertOk();

        $this->assertDatabaseHas('enrollments', [
            'id'                => $enrollment->id,
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
        ]);
        expect($response->json('data.notes'))->toContain('Customer requested an extension.')
            ->and($enrollment->fresh()->notes)->toContain('Customer requested an extension.');
    });

    it('queues Moodle reconciliation when staff extend access and give an audit reason', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_UPDATE->value]);
        Queue::fake([ProvisionEnrollmentProviderJob::class]);
        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
            'access_start_date' => '2025-01-01',
            'access_end_date'   => '2025-12-31',
        ]);
        $enrollment->update([
            'provisioning_plan' => [
                'version'     => 1,
                'providers'   => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']],
                'status'      => 'ready',
                'resolved_at' => now()->toISOString(),
            ],
            'provisioning_data' => ['providers' => ['moodle' => [
                'status' => 'success',
                'data'   => ['moodle_user_id' => 12, 'moodle_username' => 'nc0012345678', 'moodle_course_id' => 34],
            ]]],
        ]);

        $response = $this->putJson(route('api.v1.admin.enrollments.update', ['enrollment' => $enrollment->id]), [
            'access_start_date' => '1403-10-12',
            'access_end_date'   => '1405-10-10',
            'notes'             => 'Approved by support',
            'reason'            => 'Customer requested an extension.',
        ]);

        $response->assertOk()->assertJsonPath('data.access_end_date', '1405-10-10');
        $enrollment->refresh();
        expect($enrollment->access_end_date->toDateString())->toBe('2026-12-31');
        expect($enrollment->notes)->toContain('Customer requested an extension.');
        $attempt = $enrollment->provisioningAttempts()->sole();
        expect($attempt->status)->toBe(ProvisioningAttemptStatusEnum::QUEUED);
        expect($attempt->failure_metadata)->toMatchArray([
            'kind'            => 'access_reconciliation',
            'access_end_date' => '2026-12-31',
        ]);
        Queue::assertPushed(ProvisionEnrollmentProviderJob::class, fn (ProvisionEnrollmentProviderJob $job): bool => $job->attemptId === $attempt->id);
    });

    it('retries a failed Moodle revocation', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_RETRY_PROVISION->value]);
        Queue::fake([RevokeEnrollmentProviderJob::class]);
        $enrollment = Enrollment::factory()->create(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
        $enrollment->update([
            'provisioning_plan' => ['version' => 1, 'providers' => [[
                'provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready', 'configuration_issue' => null,
            ]], 'status' => 'healthy', 'resolved_at' => now()->toISOString()],
            'provisioning_data' => ['providers' => [
                'moodle' => ['status' => 'success', 'data' => ['moodle_user_id' => 12, 'moodle_course_id' => 34]],
            ]],
            'provisioning_status' => App\Enums\ProvisioningStatusEnum::HEALTHY,
        ]);
        $queuedAttemptIds = app(EnrollmentRevocationService::class)->begin($enrollment);
        $runningAttempt   = app(ProvisioningAttemptService::class)->start($queuedAttemptIds[0]);
        app(EnrollmentRevocationService::class)->fail($runningAttempt, new RuntimeException('Provider temporarily unavailable.'));

        $this->postJson(route('api.v1.admin.enrollments.retry-revocation', ['enrollment' => $enrollment->id]))
            ->assertOk();

        Queue::assertPushed(RevokeEnrollmentProviderJob::class, 1);
        expect(ProvisioningAttempt::query()->where('enrollment_id', $enrollment->id)->where('status', ProvisioningAttemptStatusEnum::QUEUED->value)->count())->toBe(1);
    });

    it('can delete cancelled enrollment with permissions', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_DELETE->value]);

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::CANCELLED,
        ]);

        $enrollmentId = $enrollment->id;

        $response = $this->deleteJson(route('api.v1.admin.enrollments.destroy', ['enrollment' => $enrollment->id]));

        $response->assertNoContent();

        $this->assertDatabaseMissing('enrollments', ['id' => $enrollmentId]);
    });

    it('cannot delete active enrollment', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_DELETE->value]);

        $enrollment = Enrollment::factory()->create([
            'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        ]);

        $response = $this->deleteJson(route('api.v1.admin.enrollments.destroy', ['enrollment' => $enrollment->id]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['enrollment_status']);

        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id]);
    });

    it('cannot access index without permissions', function (): void {
        $this->unauthorized_user();

        $response = $this->getJson(route('api.v1.admin.enrollments.index'));

        $response->assertForbidden();
    });

    it('cannot access show without permissions', function (): void {
        $this->unauthorized_user();

        $enrollment = Enrollment::factory()->create();

        $response = $this->getJson(route('api.v1.admin.enrollments.show', ['enrollment' => $enrollment->id]));

        $response->assertForbidden();
    });

    it('cannot update without permissions', function (): void {
        $this->unauthorized_user();

        $enrollment = Enrollment::factory()->create();

        $response = $this->putJson(route('api.v1.admin.enrollments.update', ['enrollment' => $enrollment->id]), [
            'notes' => 'Test',
        ]);

        $response->assertForbidden();
    });

    it('cannot delete without permissions', function (): void {
        $this->unauthorized_user();

        $enrollment = Enrollment::factory()->create();

        $response = $this->deleteJson(route('api.v1.admin.enrollments.destroy', ['enrollment' => $enrollment->id]));

        $response->assertForbidden();
    });

    it('exposes the product behind the enrolled option and filters by product scope', function (): void {
        $this->authorized_user([PermissionEnum::ENROLLMENT_VIEW_ANY->value]);

        $product = Product::factory()->create(['name' => 'کارگاه هندسه و توپولوژی - زمستان ۱۴۰۳']);
        $option  = ProductDeliveryOption::factory()->create([
            'product_id' => $product->id,
            'name'       => 'دسترسی آنلاین به کارگاه ریاضیات',
            'sku'        => 'GEO-ONLINE-1',
        ]);
        $other = ProductDeliveryOption::factory()->create([
            'name' => 'دسترسی آنلاین به دوره نامرتبط',
            'sku'  => 'UNRELATED-1',
        ]);

        $item = OrderItem::factory()->create(['product_delivery_option_id' => $option->id]);
        Enrollment::factory()->create(['order_item_id' => $item->id]);

        $otherItem = OrderItem::factory()->create(['product_delivery_option_id' => $other->id]);
        Enrollment::factory()->create(['order_item_id' => $otherItem->id]);

        // The option name alone cannot identify the purchase: the product name
        // and its productable have to travel with the row.
        $row = $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[product_delivery_option_id]' => $option->id,
        ]))->assertOk()->assertJsonCount(1, 'data.data')->json('data.data.0');

        expect($row['productDeliveryOption']['name'])->toBe('دسترسی آنلاین به کارگاه ریاضیات')
            ->and($row['product_identity']['product_id'])->toBe($product->id)
            ->and($row['product_identity']['product_name'])->toBe('کارگاه هندسه و توپولوژی - زمستان ۱۴۰۳')
            ->and($row['product_identity']['productable_type']['value'])->toBe($product->productable_type)
            ->and($row['product_identity']['productable_id'])->toBe($product->productable_id)
            ->and($row['product_identity']['productable_name'])
            ->toBe($product->productable->full_name ?? $product->productable->short_name)
            ->and($row['product_identity']['product_delivery_option_id'])->toBe($option->id)
            ->and($row['product_identity']['product_delivery_option_name'])
            ->toBe('دسترسی آنلاین به کارگاه ریاضیات')
            ->and($row['product_identity']['product_delivery_option_sku'])->toBe('GEO-ONLINE-1');

        $this->getJson(route('api.v1.admin.enrollments.index', ['filter[product_id]' => $product->id]))
            ->assertOk()->assertJsonCount(1, 'data.data');

        $this->getJson(route('api.v1.admin.enrollments.index', [
            'filter[productable_type]' => $product->productable_type,
            'filter[productable_id]'   => $product->productable_id,
        ]))->assertOk()->assertJsonCount(1, 'data.data');

        $this->getJson(route('api.v1.admin.enrollments.index', ['filter[product_search]' => 'هندسه']))
            ->assertOk()->assertJsonCount(1, 'data.data');

        $this->getJson(route('api.v1.admin.enrollments.index', ['filter[product_search]' => 'UNRELATED']))
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.productDeliveryOption.sku', 'UNRELATED-1');
    });
});
