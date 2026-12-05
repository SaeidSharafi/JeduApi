<?php

declare(strict_types=1);

use App\Console\Commands\Provisioning\ReconcileProviderAccessCommand;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Fakes\FakeLmsEightService;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

mutates(ReconcileProviderAccessCommand::class);

function reconcileAccessCommandEnrollment(): Enrollment
{
    $enrollment = createEnrollment(User::factory()->create(), DeliveryMethodEnum::LMS_EIGHT);
    $enrollment->forceFill([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => '2026-03-01',
        'provisioning_plan' => [
            'version'   => 1,
            'providers' => [[
                'provider'   => 'lms_eight',
                'applicable' => true,
                'readiness'  => 'ready',
            ]],
            'status' => 'healthy',
        ],
        'provisioning_data' => ['providers' => ['lms_eight' => [
            'status' => 'success',
            'data'   => ['lms_username' => 'reconcile_user', 'lms_course_id' => 55],
            'window' => [
                'start' => CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Tehran')->toISOString(),
                'end'   => CarbonImmutable::parse('2026-01-10 23:59:59', 'Asia/Tehran')->toISOString(),
            ],
        ]]],
    ])->saveQuietly();

    return $enrollment->fresh();
}

it('prints one stable json document and changes nothing when run twice', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $fake = new FakeLmsEightService();
    $fake->grantCourseAccess('reconcile_user', '55', new AccessWindow(null, null), 'seed');
    app()->instance(App\Contracts\Integrations\LmsEightClientContract::class, $fake);
    $enrollment = reconcileAccessCommandEnrollment();

    Artisan::call('provisioning:reconcile-access', ['--json' => true]);
    $first = Artisan::output();
    Artisan::call('provisioning:reconcile-access', ['--json' => true]);
    $second = Artisan::output();

    $document = json_decode($first, true, flags: JSON_THROW_ON_ERROR);

    expect($second)->toBe($first)
        ->and($document['summary']['drift'])->toBe(1)
        ->and($document['entries'][0]['direction'])->toBe('provider_ends_earlier')
        ->and($document['truncated'])->toBeFalse()
        ->and($enrollment->provisioningAttempts()->count())->toBe(0);
});

it('filters with the --provider option instead of a positional argument', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $fake = new FakeLmsEightService();
    $fake->grantCourseAccess('reconcile_user', '55', new AccessWindow(null, null), 'seed');
    app()->instance(App\Contracts\Integrations\LmsEightClientContract::class, $fake);
    reconcileAccessCommandEnrollment();

    Artisan::call('provisioning:reconcile-access', ['--provider' => 'lms_eight', '--json' => true]);
    $document = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($document['provider'])->toBe('lms_eight')
        ->and($document['summary']['providers_compared'])->toBe(1);
});

it('marks the report truncated when the limit is reached and warns on the table', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00', 'Asia/Tehran'));
    $fake = new FakeLmsEightService();
    $fake->grantCourseAccess('reconcile_user', '55', new AccessWindow(null, null), 'seed');
    app()->instance(App\Contracts\Integrations\LmsEightClientContract::class, $fake);
    reconcileAccessCommandEnrollment();
    reconcileAccessCommandEnrollment();

    Artisan::call('provisioning:reconcile-access', ['--json' => true, '--limit' => 1]);
    $document = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($document['truncated'])->toBeTrue()
        ->and($document['summary']['enrollments_scanned'])->toBe(1);

    Artisan::call('provisioning:reconcile-access', ['--limit' => 1]);
    expect(Artisan::output())->toContain('Only the first 1 enrollment(s) were inspected');
});

it('fails for an unknown provider', function (): void {
    $this->artisan('provisioning:reconcile-access', ['--provider' => 'nope'])->assertFailed();
});
