<?php

declare(strict_types=1);

use App\Enums\ProvisioningAttemptStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Models\Enrollment;
use App\Models\ProvisioningAttempt;
use App\Services\Provisioning\ProvisioningDiagnosticsService;

mutates(ProvisioningDiagnosticsService::class);

it('exposes the provider failure message verbatim', function (string $lastError): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->update([
        'provisioning_plan'   => ['version' => 1, 'providers' => [['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready']], 'status' => 'degraded'],
        'provisioning_status' => 'degraded',
        'provisioning_data'   => ['providers' => ['moodle' => ['status' => 'failed', 'last_error' => $lastError, 'data' => ['moodle_user_id' => 4, 'moodle_course_id' => 9]]]],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment);

    expect($diagnostics->status)->toBe('degraded')
        ->and($diagnostics->providers[0]->safe_error)->toBe($lastError)
        ->and($diagnostics->providers[0]->references)->toBe(['moodle_user_id' => 4, 'moodle_course_id' => 9]);
})->with([
    'authored message' => ['IMS student outcome is ambiguous; manual verification required.'],
    // The diagnostics audience already sees the learner's email and id on the same
    // page, so the storage/API path keeps them; only the log channel scrubs PII.
    'upstream message with learner PII' => ['Moodle rejected test@example.com for 09123456789'],
]);

it('excludes access material and unexpected keys from diagnostic references', function (bool $advanced): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->update([
        'provisioning_plan' => ['providers' => [['provider' => 'spotplayer', 'applicable' => true, 'readiness' => 'ready']]],
        'provisioning_data' => ['providers' => ['spotplayer' => [
            'status' => 'success',
            'data'   => [
                'spot_id'       => 'asset-1',
                'license_key'   => 'private-license',
                'player_url'    => 'https://player.example.test/access/private-token',
                'course_url'    => 'https://example.test/course?ticket=private-ticket',
                'login_path'    => '/login/private-ticket',
                'unknown_field' => 'unexpected-value',
            ],
        ]]],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment, $advanced);
    $summary     = $advanced ? $diagnostics->summary : $diagnostics;

    expect($summary->providers[0]->references)->toBe(['spot_id' => 'asset-1']);
})->with([false, true]);

it('redacts legacy validation secrets and omits the credential-bearing Skyroom endpoint', function (): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->updateQuietly([
        'provisioning_plan' => ['providers' => [['provider' => 'skyroom', 'applicable' => true, 'readiness' => 'ready']]],
        'provisioning_data' => ['providers' => ['skyroom' => ['status' => 'manual_action_required']]],
    ]);
    ProvisioningAttempt::create([
        'enrollment_id'    => $enrollment->id,
        'provider'         => ProvisioningProviderEnum::SKYROOM,
        'trigger'          => ProvisioningTriggerEnum::PAYMENT,
        'status'           => ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED,
        'sequence'         => 1,
        'retryable'        => false,
        'failure_metadata' => [
            'endpoint'          => 'https://skyroom.example.test/api/private-api-key',
            'validation_errors' => ['api_key' => ['Rejected private-api-key'], 'room_id' => ['Room not found.']],
            'raw_body_snippet'  => 'Provider request to https://skyroom.example.test/api/private-api-key failed.',
        ],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment, true);

    expect($diagnostics->summary->providers[0]->safe_error)->toContain('room_id: Room not found.')
        ->and($diagnostics->summary->providers[0]->safe_error)->not->toContain('private-api-key')
        ->and($diagnostics->attempts[0]->safe_error)->not->toContain('private-api-key')
        ->and($diagnostics->attempts[0]->context)->not->toHaveKey('endpoint')
        ->and($diagnostics->attempts[0]->context['raw_body_snippet'])->toBe('Provider request to [REDACTED URL] failed.')
        ->and($diagnostics->attempts[0]->context['validation_errors']['api_key'])->toBe('[REDACTED]');
});

it('falls back to the failure message when validation metadata is empty', function (): void {
    $enrollment = Enrollment::factory()->create([
        'provisioning_data' => ['providers' => ['ims' => ['status' => 'manual_action_required', 'last_error' => 'اعتبارسنجی اطلاعات در درگاه /api/v2/student ناموفق بود.']]],
    ]);
    $enrollment->update([
        'provisioning_plan'   => ['version' => 1, 'providers' => [['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready']], 'status' => 'ready'],
        'provisioning_status' => 'manual_action_required',
    ]);
    ProvisioningAttempt::create([
        'enrollment_id'    => $enrollment->id,
        'provider'         => ProvisioningProviderEnum::IMS,
        'trigger'          => ProvisioningTriggerEnum::PAYMENT,
        'status'           => ProvisioningAttemptStatusEnum::MANUAL_ACTION_REQUIRED,
        'sequence'         => 1,
        'retryable'        => false,
        'failure_metadata' => ['http_status' => 422, 'endpoint' => '/api/v2/student', 'validation_errors' => []],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment);

    expect($diagnostics->providers[0]->safe_error)
        ->toBe('اعتبارسنجی اطلاعات در درگاه /api/v2/student ناموفق بود.');
});

it('renders provider validation details one line per field', function (): void {
    $enrollment = Enrollment::factory()->create([
        'provisioning_data' => ['providers' => ['ims' => ['status' => 'failed', 'last_error' => 'validation failed']]],
    ]);
    $enrollment->update([
        'provisioning_plan'   => ['version' => 1, 'providers' => [['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready']], 'status' => 'degraded'],
        'provisioning_status' => 'degraded',
    ]);
    ProvisioningAttempt::create([
        'enrollment_id'    => $enrollment->id,
        'provider'         => ProvisioningProviderEnum::IMS,
        'trigger'          => ProvisioningTriggerEnum::PAYMENT,
        'status'           => ProvisioningAttemptStatusEnum::FAILED,
        'sequence'         => 1,
        'retryable'        => false,
        'failure_metadata' => [
            'http_status'       => 422,
            'endpoint'          => '/api/v2/student',
            'validation_errors' => [
                'gender'   => ['The selected gender is invalid.'],
                'civil_id' => ['The civil ID 1234567890 is invalid.'],
                'email'    => ['The email test@example.com is invalid.'],
            ],
        ],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment);

    expect($diagnostics->providers[0]->safe_error)
        ->toContain('gender: The selected gender is invalid.')
        ->toContain('civil_id: The civil ID 1234567890 is invalid.')
        ->toContain('email: The email test@example.com is invalid.')
        ->not->toContain('["');
});

it('returns the failure message and full context per attempt', function (): void {
    $enrollment = Enrollment::factory()->create();
    ProvisioningAttempt::create([
        'enrollment_id'    => $enrollment->id,
        'provider'         => ProvisioningProviderEnum::IMS,
        'trigger'          => ProvisioningTriggerEnum::PAYMENT,
        'status'           => ProvisioningAttemptStatusEnum::FAILED,
        'sequence'         => 1,
        'retryable'        => false,
        'failure_message'  => 'IMS rejected test@example.com',
        'failure_metadata' => [
            'http_status'      => 422,
            'endpoint'         => '/api/v2/student?debug=1',
            'function'         => 'storeStudent',
            'raw_body_snippet' => 'civil_id 1234567890 is invalid',
        ],
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment, true);

    expect($diagnostics->attempts[0]->safe_error)->toBe('IMS rejected test@example.com')
        ->and($diagnostics->attempts[0]->context)->toMatchArray([
            'http_status' => 422,
            'function'    => 'storeStudent',
            'endpoint'    => '/api/v2/student',
        ])
        ->and($diagnostics->attempts[0]->context['raw_body_snippet'])->toBe('civil_id 1234567890 is invalid');
});

it('returns newest attempt history first and preserves terminal retryability', function (): void {
    $enrollment = Enrollment::factory()->create();
    ProvisioningAttempt::create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::MOODLE,
        'trigger'       => ProvisioningTriggerEnum::PAYMENT,
        'status'        => ProvisioningAttemptStatusEnum::FAILED,
        'sequence'      => 1,
        'retryable'     => false,
    ]);
    ProvisioningAttempt::create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::MOODLE,
        'trigger'       => ProvisioningTriggerEnum::RETRY,
        'status'        => ProvisioningAttemptStatusEnum::FAILED,
        'sequence'      => 2,
        'retryable'     => true,
    ]);
    ProvisioningAttempt::create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::SPOTPLAYER,
        'trigger'       => ProvisioningTriggerEnum::PAYMENT,
        'status'        => ProvisioningAttemptStatusEnum::SUCCEEDED,
        'sequence'      => 1,
        'retryable'     => false,
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment, true);

    expect($diagnostics->attempts[0]->provider)->toBe('spotplayer')
        ->and($diagnostics->attempts[1]->sequence)->toBe(2)
        ->and($diagnostics->attempts[2]->sequence)->toBe(1)
        ->and($diagnostics->attempts[0]->created_at)->not->toBeNull();
});

it('projects recorded retry eligibility rather than assuming every unsuccessful outcome can be retried', function (bool $retryable): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->update([
        'provisioning_plan' => ['version' => 1, 'providers' => [
            ['provider' => 'moodle', 'applicable' => true, 'readiness' => 'ready'],
            ['provider' => 'ims', 'applicable' => true, 'readiness' => 'ready'],
        ], 'status' => 'degraded'],
        'provisioning_data' => ['providers' => [
            'moodle' => ['status' => 'failed'],
            'ims'    => ['status' => 'manual_action_required'],
        ]],
    ]);
    ProvisioningAttempt::create([
        'enrollment_id' => $enrollment->id,
        'provider'      => ProvisioningProviderEnum::MOODLE,
        'trigger'       => ProvisioningTriggerEnum::PAYMENT,
        'status'        => ProvisioningAttemptStatusEnum::FAILED,
        'sequence'      => 1,
        'retryable'     => $retryable,
    ]);

    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment, true);

    expect($diagnostics->summary->providers[0]->retryable)->toBe($retryable)
        ->and($diagnostics->summary->providers[1]->retryable)->toBeFalse()
        ->and($diagnostics->attempts[0]->retryable)->toBe($retryable)
        ->and($diagnostics->attempts[0]->classification)->toBe($retryable ? 'recoverable' : 'terminal');
})->with([true, false]);

it('returns empty typed collections when no providers or attempts exist', function (): void {
    $enrollment = Enrollment::factory()->create();
    $enrollment->update(['provisioning_plan' => ['version' => 1, 'providers' => []], 'provisioning_status' => 'healthy']);
    $diagnostics = app(ProvisioningDiagnosticsService::class)->diagnostics($enrollment->fresh(), true);

    expect($diagnostics->summary->providers)->toHaveCount(0)
        ->and($diagnostics->attempts)->toHaveCount(0);
});
