<?php

declare(strict_types=1);

use App\Actions\Shop\Student\GetLmsEightEntryUrlAction;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Models\Enrollment;
use App\Models\User;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(GetLmsEightEntryUrlAction::class);

beforeEach(function (): void {
    $this->customer();
});

/*
|--------------------------------------------------------------------------
| Student LMS Eight entry
|--------------------------------------------------------------------------
*/

it('returns a one-time entry url and its expiry for a provisioned enrollment', function (): void {
    $enrollment = lmsEightSsoEnrollment($this->user);
    $url        = 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/first-ticket';

    $this->mock(LmsEightClientContract::class, function ($mock) use ($enrollment, $url): void {
        $mock->shouldReceive('createLoginUrl')
            ->once()
            ->with(
                'nc0012345678',
                '/learn/88',
                'enrollment:'.$enrollment->uuid.':entry',
            )
            ->andReturn(new LmsEightLoginUrlData($url, '2026-12-06T12:00:00+00:00'));
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertOk()
        ->assertJsonPath('data.url', $url)
        ->assertJsonPath('data.expires_at', '1405-09-15 15:30:00');
});

it('returns 422 when lms eight provisioning is incomplete', function (array $provisioningData): void {
    $enrollment = lmsEightSsoEnrollment($this->user, ['provisioning_data' => $provisioningData]);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __('messages.enrollments.provisioning_incomplete')]);
})->with([
    'no stored reference'           => [[]],
    'reference without a course id' => [[
        'providers' => [
            'lms_eight' => [
                'status' => 'success',
                'data'   => ['lms_username' => 'nc0012345678'],
            ],
        ],
    ]],
]);

it('returns 404 for another student enrollment', function (): void {
    $otherUser  = User::factory()->create();
    $enrollment = lmsEightSsoEnrollment($otherUser);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertNotFound()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_found')]);
});

it('refuses entry without a live access window and never asks the client for a ticket', function (
    array $overrides,
    string $message,
): void {
    $enrollment = lmsEightSsoEnrollment($this->user, $overrides);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __($message)]);
})->with([
    'expired window' => [
        ['access_start_date' => '2025-01-01', 'access_end_date' => '2025-12-31'],
        'messages.enrollments.access_expired',
    ],
    'window without a start' => [
        ['access_start_date' => null, 'access_end_date' => null],
        'messages.enrollments.access_window_missing',
    ],
    'suspended enrollment' => [
        ['enrollment_status' => EnrollmentStatusEnum::SUSPENDED],
        'messages.enrollments.access_suspended',
    ],
]);

it('mints a fresh ticket on every request', function (): void {
    $enrollment = lmsEightSsoEnrollment($this->user);
    $firstUrl   = 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/first-ticket';
    $secondUrl  = 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/second-ticket';

    $this->mock(LmsEightClientContract::class, function ($mock) use ($firstUrl, $secondUrl): void {
        $mock->shouldReceive('createLoginUrl')
            ->twice()
            ->andReturn(
                new LmsEightLoginUrlData($firstUrl, '2026-12-06T12:00:00+00:00'),
                new LmsEightLoginUrlData($secondUrl, '2026-12-06T12:00:30+00:00'),
            );
    });

    $route = route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]);

    $firstResponse  = $this->postJson($route)->assertOk();
    $secondResponse = $this->postJson($route)->assertOk();

    expect($firstResponse->json('data.url'))->toBe($firstUrl)
        ->and($secondResponse->json('data.url'))->toBe($secondUrl)
        ->and($firstResponse->json('data.url'))->not->toBe($secondResponse->json('data.url'));
});

it('returns 422 for an enrollment that is not delivered by lms eight', function (): void {
    $enrollment = createEnrollment($this->user, DeliveryMethodEnum::IN_PERSON);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __('messages.enrollments.not_lms_eight')]);
});

it('looks up an active course destination when a future-start grant had no stored course URL', function (?string $storedUrl): void {
    $enrollment = lmsEightSsoEnrollment($this->user, [], ['course_url' => $storedUrl]);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('listActiveCourses')->once()->with('nc0012345678', Mockery::type('string'))->andReturn([
            ['id' => 10, 'url' => 'https://window.eight.ir/learn/10'],
            ['id' => '88', 'url' => 'https://window.eight.ir/learn/88?section=intro'],
        ]);
        $mock->shouldReceive('createLoginUrl')->once()->with('nc0012345678', '/learn/88?section=intro', Mockery::type('string'))
            ->andReturn(new LmsEightLoginUrlData('https://apiwindow.eight.ir/api/shop/v1/sso/consume/ticket', '2026-12-06T12:00:00+00:00'));
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))->assertOk();
})->with([
    'retired host'          => ['https://lms.eight.ir/learn/88'],
    'untrusted host'        => ['https://evil.example/learn/88'],
    'no stored destination' => [null],
]);

it('mints a ticket without a redirect when no safe course destination exists', function (): void {
    $enrollment = lmsEightSsoEnrollment($this->user, [], ['course_url' => null]);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('listActiveCourses')->once()->andReturn([
            ['id' => 88, 'url' => 'https://lms.eight.ir/learn/88'],
        ]);
        $mock->shouldReceive('createLoginUrl')
            ->once()
            ->with('nc0012345678', null, Mockery::type('string'))
            ->andReturn(new LmsEightLoginUrlData(
                'https://apiwindow.eight.ir/api/shop/v1/sso/consume/ticket',
                '2026-12-06T12:00:00+00:00',
            ));
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertOk();
});

it('mints a ticket when the optional course lookup fails', function (): void {
    $enrollment = lmsEightSsoEnrollment($this->user, [], ['course_url' => null]);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('listActiveCourses')->once()->andThrow(
            new App\Exceptions\Integrations\RecoverableProvisioningException('No request budget.', 429),
        );
        $mock->shouldReceive('createLoginUrl')
            ->once()
            ->with('nc0012345678', null, Mockery::type('string'))
            ->andReturn(new LmsEightLoginUrlData(
                'https://apiwindow.eight.ir/api/shop/v1/sso/consume/ticket',
                '2026-12-06T12:00:00+00:00',
            ));
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertOk();
});

it('does not request a ticket for an intended extension whose confirmed grant has lapsed', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $enrollment                                       = lmsEightSsoEnrollment($this->user);
    $provisioning                                     = $enrollment->provisioning_data;
    $provisioning['providers']['lms_eight']['window'] = [
        'start' => '2025-12-31T20:30:00Z',
        'end'   => '2026-02-01T20:29:59Z',
    ];
    $enrollment->forceFill(['provisioning_data' => $provisioning])->saveQuietly();

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('createLoginUrl');
        $mock->shouldNotReceive('listActiveCourses');
    });

    $this->postJson(route('api.v1.shop.student.courses.lms-eight.sso', ['enrollment' => $enrollment->uuid]))
        ->assertUnprocessable();
});

/**
 * A provisioned LMS Eight enrollment whose stored reference is complete.
 *
 * @param  array<string, mixed>  $overrides
 * @param  array<string, mixed>  $referenceOverrides
 */
function lmsEightSsoEnrollment(
    User $customer,
    array $overrides = [],
    array $referenceOverrides = [],
): Enrollment {
    $enrollment = createEnrollment($customer, DeliveryMethodEnum::LMS_EIGHT);

    $reference = array_merge([
        'lms_username'   => 'nc0012345678',
        'lms_course_id'  => 88,
        'course_url'     => 'https://window.eight.ir/learn/88',
        'provisioned_at' => '2026-01-01T00:00:00+00:00',
    ], $referenceOverrides);

    $enrollment->forceFill(array_merge([
        'enrollment_status' => EnrollmentStatusEnum::ACTIVE,
        'access_start_date' => '2026-01-01',
        'access_end_date'   => null,
        'revocation_status' => null,
        'provisioning_data' => [
            'providers' => [
                'lms_eight' => [
                    'status' => 'success',
                    'data'   => $reference,
                ],
            ],
        ],
    ], $overrides))->saveQuietly();

    return $enrollment->refresh();
}
