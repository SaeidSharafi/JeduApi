<?php

declare(strict_types=1);

use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningTriggerEnum;
use App\Jobs\Middleware\ProviderRateLimit;
use App\Jobs\Provisioning\ProvisionEnrollmentProviderJob;
use App\Jobs\Provisioning\RevokeEnrollmentProviderJob;
use App\Models\Enrollment;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\RateLimiter;

mutates(ProviderRateLimit::class);

beforeEach(function (): void {
    RateLimiter::clear(ProviderRateLimit::KEY);
});

function rateLimitedJob(ProvisioningProviderEnum $provider): ProvisionEnrollmentProviderJob
{
    $enrollment = Enrollment::factory()->create();
    $attempt    = app(ProvisioningAttemptService::class)->queue(
        $enrollment,
        ProvisioningTriggerEnum::PAYMENT,
        provider: $provider,
    );

    return new ProvisionEnrollmentProviderJob($attempt->id);
}

function attachedQueueJob(): object
{
    return new class
    {
        public ?int $released = null;

        public function release(int $delay = 0): void
        {
            $this->released = $delay;
        }
    };
}

it('lets a non-lms-eight job through without spending the shared budget', function (): void {
    for ($attempt = 0; $attempt < 60; $attempt++) {
        RateLimiter::hit(ProviderRateLimit::KEY, 60);
    }

    $job      = rateLimitedJob(ProvisioningProviderEnum::MOODLE);
    $queue    = attachedQueueJob();
    $job->job = $queue;
    $calls    = 0;

    app(ProviderRateLimit::class)->handle($job, function (object $value) use (&$calls): void {
        $calls++;
    });

    expect($calls)->toBe(1)
        ->and($queue->released)->toBeNull();
});

it('runs sixty lms eight jobs a minute and releases the next for a minute', function (): void {
    for ($attempt = 0; $attempt < 59; $attempt++) {
        RateLimiter::hit(ProviderRateLimit::KEY, 60);
    }

    $middleware = app(ProviderRateLimit::class);
    $calls      = 0;
    $next       = function (object $value) use (&$calls): void {
        $calls++;
    };

    $middleware->handle(rateLimitedJob(ProvisioningProviderEnum::LMS_EIGHT), $next);
    expect($calls)->toBe(1);

    $job      = rateLimitedJob(ProvisioningProviderEnum::LMS_EIGHT);
    $queue    = attachedQueueJob();
    $job->job = $queue;
    $middleware->handle($job, $next);

    expect($calls)->toBe(1)
        ->and($queue->released)->toBe(60);
});

it('is attached to both lms eight queue jobs', function (): void {
    $provisioning = new ProvisionEnrollmentProviderJob(1);
    $revocation   = new RevokeEnrollmentProviderJob(1);

    expect($provisioning->middleware())->toHaveCount(1)
        ->and($provisioning->middleware()[0])->toBeInstanceOf(ProviderRateLimit::class)
        ->and($revocation->middleware())->toHaveCount(1)
        ->and($revocation->middleware()[0])->toBeInstanceOf(ProviderRateLimit::class);
});
