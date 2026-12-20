<?php

declare(strict_types=1);

use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\ProvisioningAttempt;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\Queue;

covers(ProvisioningAttemptService::class);

it('persists the full provider context with secrets redacted', function (): void {
    $enrollment = Enrollment::factory()->create();
    $attempt    = ProvisioningAttempt::create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::IMS,
        'trigger'       => ProvisioningTriggerEnum::PAYMENT,
        'status'        => ProvisioningAttemptStatusEnum::RUNNING,
        'sequence'      => 1,
        'retryable'     => false,
    ]);

    $exception = new UnrecoverableProvisioningException(
        'IMS rejected the student.',
        422,
        null,
        [
            'http_status'       => 422,
            'endpoint'          => '/api/v2/student',
            'function'          => 'storeStudent',
            'api_token'         => 'do-not-store',
            'provider_trace_id' => 'trace-9',
            'raw_body_snippet'  => '{"message":"email test@example.com is taken"}',
            'validation_errors' => ['gender' => ['The selected gender is invalid.']],
        ]
    );

    // Mirrors ProvisionEnrollmentProviderJob, which hands the exception's metaData
    // to fail() as its own argument.
    app(ProvisioningAttemptService::class)->fail($attempt, $exception, true, $exception->metaData);

    $metadata = $attempt->fresh()->failure_metadata;

    expect($metadata)->toMatchArray([
        'http_status'       => 422,
        'endpoint'          => '/api/v2/student',
        'function'          => 'storeStudent',
        'api_token'         => '[REDACTED]',
        'provider_trace_id' => 'trace-9',
    ])
        // Learner PII is kept on the storage path deliberately; only the log scrubs it.
        ->and($metadata['raw_body_snippet'])->toBe('{"message":"email test@example.com is taken"}')
        ->and($metadata['validation_errors'])->toBe(['gender' => 'The selected gender is invalid.']);
});

it('refuses managed provisioning attempts for a saved-course enrollment', function (): void {
    Queue::fake();
    $item = OrderItem::factory()->create([
        'product_delivery_option_id' => null,
        'name'                       => 'Saved Course',
        'sku'                        => 'saved-attempt-course',
        'product_data_snapshot_json' => ['historical_course' => [
            'name'             => 'Saved Course',
            'short_name'       => 'Saved',
            'uuid'             => 'saved-attempt-course',
            'price'            => 1000,
            'delivery_method'  => 'lms_moodle',
            'fulfillment_type' => 'online_service',
            'details_json'     => ['ims_course_code' => 'SAVED-ATTEMPT'],
        ]],
    ]);
    $enrollment = Enrollment::factory()->create([
        'order_item_id'              => $item->id,
        'order_id'                   => $item->order_id,
        'product_delivery_option_id' => null,
    ]);
    $service = app(ProvisioningAttemptService::class);

    expect(fn () => $service->queue($enrollment, ProvisioningTriggerEnum::PAYMENT))
        ->toThrow(UnrecoverableProvisioningException::class)
        ->and($service->recordAccessReconciliation($enrollment, ['reason' => 'Window repair check']))
        ->toBeFalse()
        ->and(ProvisioningAttempt::query()->where('enrollment_id', $enrollment->id)->exists())->toBeFalse();
});
