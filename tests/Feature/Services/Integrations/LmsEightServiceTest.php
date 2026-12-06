<?php

declare(strict_types=1);

use App\Data\Integrations\LmsEightLoginUrlData;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Setting;
use App\Services\Integrations\LmsEightService;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

mutates(LmsEightService::class);

beforeEach(function (): void {
    RateLimiter::clear(lmsEightTestBucket('test-key'));
    RateLimiter::clear(lmsEightTestBucket('other-key'));
});

function lmsEightTestBucket(string $key): string
{
    return LmsEightService::RATE_LIMIT_KEY.':'.hash('sha256', $key);
}

/** @param array<string, mixed> $overrides */
function lmsEightService(array $overrides = []): LmsEightService
{
    Setting::query()->updateOrCreate(
        ['key' => 'lms_eight'],
        [
            'value' => array_replace([
                'enabled'  => true,
                'base_url' => 'https://apiwindow.eight.ir/api/shop/v1',
                'api_key'  => 'test-key',
                'origin'   => 'https://api.eight.ir',
                'timeout'  => 15,
            ], $overrides),
            'type'  => 'json',
            'group' => 'integrations',
        ],
    );

    app(App\Services\SettingsService::class)->forget();

    return app(LmsEightService::class);
}

it('sends real contact fields for a new learner when creating a user', function (): void {
    Http::fake([
        'https://apiwindow.eight.ir/api/shop/v1/users/nc1' => Http::response(['error' => ['code' => 'username_not_found']], 404),
        'https://apiwindow.eight.ir/api/shop/v1/users'     => Http::response(['data' => ['username' => 'nc1']], 201),
    ]);

    lmsEightService()->createOrSyncUser('nc1', 'Ali', 'Sample', 'ali@example.test', '09120000000', 'user-create:7:v1', 'enrollment:uuid:provision');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url()                                             === 'https://apiwindow.eight.ir/api/shop/v1/users'
        && $request->hasHeader('Origin', 'https://api.eight.ir')
        && $request->hasHeader('Authorization', 'Bearer test-key')
        && $request->hasHeader('X-Request-ID', 'enrollment:uuid:provision')
        && str_starts_with((string) $request->header('Idempotency-Key')[0], 'user-create:7:v1:')
        && $request->data() === [
            'username'   => 'nc1',
            'first_name' => 'Ali',
            'last_name'  => 'Sample',
            'email'      => 'ali@example.test',
            'phone'      => '09120000000',
        ]);
});

it('keeps existing contact fields when syncing an existing learner', function (): void {
    Http::fake([
        'https://apiwindow.eight.ir/api/shop/v1/users/nc1' => Http::response([
            'data' => [
                'username'   => 'nc1',
                'first_name' => 'Ali',
                'last_name'  => 'Sample',
                'email'      => 'existing@example.test',
                'phone'      => '09121111111',
            ],
        ], 200),
        'https://apiwindow.eight.ir/api/shop/v1/users' => Http::response(['data' => ['username' => 'nc1']], 200),
    ]);

    lmsEightService()->createOrSyncUser('nc1', 'Ali', 'Sample', 'new@example.test', '09120000000', 'user-create:7:v1', 'enrollment:uuid:provision');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url()                                             === 'https://apiwindow.eight.ir/api/shop/v1/users'
        && ! array_key_exists('email', $request->data())
        && ! array_key_exists('phone', $request->data()));
});

it('grants the resolved window as UTC ISO-8601 on the course endpoint', function (): void {
    Http::fake(['*' => Http::response(['data' => ['status' => 'active']], 200)]);
    $window = new AccessWindow(
        CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        CarbonImmutable::parse('2026-02-01T23:59:59Z'),
    );

    lmsEightService()->grantCourseAccess('nc1', '88', $window, 'enrollment:uuid:provision');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url()                                             === 'https://apiwindow.eight.ir/api/shop/v1/users/nc1/courses/88'
        && $request['starts_at']                                       === '2026-01-01T00:00:00.000000Z'
        && $request['ends_at']                                         === '2026-02-01T23:59:59.000000Z');
});

it('refuses an end without a start before calling the provider', function (): void {
    Http::fake();

    expect(fn (): mixed => lmsEightService()->grantCourseAccess(
        'nc1',
        '88',
        new AccessWindow(null, CarbonImmutable::parse('2026-02-01T23:59:59Z')),
        'enrollment:uuid:provision',
    ))->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.invalid_access_window'));

    Http::assertNothingSent();
});

it('classifies rate limiting as recoverable after the advertised delay', function (): void {
    Http::fake([
        '*' => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '42']),
    ]);

    try {
        lmsEightService()->grantCourseAccess(
            'nc1',
            '88',
            new AccessWindow(null, null),
            'enrollment:uuid:provision',
        );
        $this->fail('Expected a recoverable provisioning failure.');
    } catch (RecoverableProvisioningException $exception) {
        expect($exception->metaData['retry_after'])->toBe(42)
            ->and($exception->metaData['errorcode'])->toBe('rate_limit_exceeded');
    }
});

it('classifies server errors as recoverable and validation errors as manual action', function (string $body, int $status, string $exceptionClass): void {
    Http::fake(['*' => Http::response(json_decode($body, true), $status)]);

    expect(fn (): mixed => lmsEightService()->grantCourseAccess(
        'nc1',
        '88',
        new AccessWindow(null, null),
        'enrollment:uuid:provision',
    ))->toThrow($exceptionClass);
})->with([
    'server error'  => ['{"error":{"code":"internal_error"}}', 500, RecoverableProvisioningException::class],
    'validation'    => ['{"error":{"code":"validation_failed","details":{"fields":{"ends_at":["invalid"]}}}}', 422, UnrecoverableProvisioningException::class],
    'source denied' => ['{"error":{"code":"source_denied"}}', 403, UnrecoverableProvisioningException::class],
]);

it('keeps provider validation fields in the manual-action metadata', function (): void {
    Http::fake([
        '*' => Http::response([
            'error' => [
                'code'    => 'validation_failed',
                'message' => 'invalid',
                'details' => ['fields' => ['ends_at' => ['The ends at is invalid.']]],
            ],
        ], 422),
    ]);

    try {
        lmsEightService()->grantCourseAccess('nc1', '88', new AccessWindow(null, null), 'req');
        $this->fail('Expected an unrecoverable provisioning failure.');
    } catch (UnrecoverableProvisioningException $exception) {
        expect($exception->metaData['validation_errors'])->toBe([
            'ends_at' => ['The ends at is invalid.'],
        ]);
    }
});

it('treats a 403 course_access_denied as a missing resource rather than a config failure', function (): void {
    Http::fake([
        '*' => Http::response(['error' => ['code' => 'course_access_denied']], 403),
    ]);

    expect(fn (): array => lmsEightService()->getCourseProgress('nc1', '88', 'req'))
        ->toThrow(ResourceNotProvisionedException::class);
});

it('mints one entry url and rejects a link outside the approved hosts', function (string $url, bool $allowed): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04T12:30:00Z'));

    Http::fake([
        '*' => Http::response([
            'data' => ['url' => $url, 'expires_at' => '2026-12-04T12:31:00+00:00'],
        ], 201),
    ]);

    $attempt = fn (): LmsEightLoginUrlData => lmsEightService()->createLoginUrl('nc1', '/panel', 'enrollment:uuid:sso');

    if ($allowed) {
        $ticket = $attempt();
        expect($ticket->url)->toBe($url)
            ->and($ticket->expires_at)->toBe('2026-12-04T12:31:00+00:00');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url()                                             === 'https://apiwindow.eight.ir/api/shop/v1/sso/login-url'
            && $request->data()                                            === ['username' => 'nc1', 'redirect_url' => '/panel']);
    } else {
        expect($attempt)->toThrow(UnrecoverableProvisioningException::class, __('messages.provisioning.lms_eight_link_host_invalid'));
    }
})->with([
    'api host'     => ['https://apiwindow.eight.ir/api/shop/v1/sso/consume/TOKEN', true],
    'learn host'   => ['https://window.eight.ir/learn/88', true],
    'retired host' => ['https://lms.eight.ir/api/shop/v1/sso/consume/TOKEN', false],
    'other host'   => ['https://example.com/sso/consume/TOKEN', false],
    'cleartext'    => ['http://apiwindow.eight.ir/sso/consume/TOKEN', false],
    'relative'     => ['//window.eight.ir/learn/88', false],
    'other port'   => ['https://window.eight.ir:444/learn/88', false],
    'credentials'  => ['https://user@window.eight.ir/learn/88', false],
]);

it('unwraps the provider data envelope for the read endpoints', function (): void {
    Http::fake([
        '*/users/nc1/courses' => Http::response(['data' => [
            ['id' => '88', 'slug' => 'course', 'title' => 'Course', 'role' => 'student', 'url' => 'https://window.eight.ir/learn/88'],
        ]], 200),
        '*/courses/88/modules*' => Http::response(['data' => [
            ['id' => 'lesson_1', 'type' => 'lesson', 'title' => 'Lesson', 'section_id' => '1', 'section_title' => 'Intro', 'url' => 'https://window.eight.ir/learn/88/lesson_1'],
        ]], 200),
        '*/users/nc1/courses/88/progress' => Http::response(['data' => [
            'progress_percent' => 42.5,
            'completed'        => false,
            'grade_percent'    => 78.25,
            'modules'          => [],
        ]], 200),
    ]);

    $client = lmsEightService();

    expect($client->listActiveCourses('nc1', 'req'))->toHaveCount(1)
        ->and($client->listActiveCourses('nc1', 'req')[0]['id'])->toBe('88')
        ->and($client->listCourseModules('88', 'nc1', null, 'req'))->toHaveCount(1)
        ->and($client->getCourseProgress('nc1', '88', 'req')['progress_percent'])->toBe(42.5);
});

it('sends an empty json object rather than an array for an unlimited window', function (): void {
    Http::fake(['*' => Http::response(['data' => []], 200)]);

    lmsEightService()->grantCourseAccess('nc1', '88', new AccessWindow(null, null), 'req');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && mb_trim($request->body())                                   === '{}');
});

it('spends one per-key token for every outgoing call', function (): void {
    Http::fake([
        '*' => Http::response(['data' => []], 200),
    ]);

    $client = lmsEightService();
    $client->createOrSyncUser('nc1', 'Ali', 'Sample', 'ali@example.test', '09120000000', 'user-create:7:v1', 'req-a');
    $client->grantCourseAccess('nc1', '88', new AccessWindow(null, null), 'req-b');
    $client->listActiveCourses('nc1', 'req-c');

    expect(RateLimiter::attempts(lmsEightTestBucket('test-key')))->toBe(4);
    Http::assertSentCount(4);
});

it('refuses the sixty-first call in a minute as recoverable with a retry delay', function (): void {
    Http::fake();

    for ($attempt = 0; $attempt < LmsEightService::RATE_LIMIT_PER_MINUTE; $attempt++) {
        RateLimiter::hit(lmsEightTestBucket('test-key'), 60);
    }

    try {
        lmsEightService()->grantCourseAccess('nc1', '88', new AccessWindow(null, null), 'req');
        $this->fail('Expected a recoverable provisioning failure.');
    } catch (RecoverableProvisioningException $exception) {
        expect($exception->metaData['retry_after'])->toBeGreaterThan(0)
            ->and($exception->metaData['retry_after'])->toBeLessThanOrEqual(60);
    }

    Http::assertNothingSent();
});

it('does not make requests with invalid runtime connection settings', function (array $overrides): void {
    Http::fake();
    $client = lmsEightService($overrides);

    expect($client->isReady())->toBeFalse()
        ->and(fn () => $client->listActiveCourses('nc1', 'req'))->toThrow(UnrecoverableProvisioningException::class);
    Http::assertNothingSent();
})->with([
    'retired base'   => [['base_url' => 'https://lms.eight.ir/api/shop/v1']],
    'unrelated base' => [['base_url' => 'https://example.com/api/shop/v1']],
    'cleartext base' => [['base_url' => 'http://apiwindow.eight.ir/api/shop/v1']],
    'invalid origin' => [['origin' => 'https://api.eight.ir/path']],
]);

it('fails closed without passing unsafe course and module links through', function (): void {
    Http::fake(['*' => Http::response(['data' => [['id' => '88', 'url' => 'http://window.eight.ir/learn/88']]])]);
    $client = lmsEightService();

    expect($client->listActiveCourses('nc1', 'req'))->toBe([['id' => '88']])
        ->and($client->listCourseModules('88', 'nc1', null, 'req'))->toBe([['id' => '88']]);
});

it('rejects unusable ticket expiry metadata', function (mixed $expiry): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04T12:30:00Z'));
    Http::fake(['*' => Http::response(['data' => [
        'url'        => 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/ticket',
        'expires_at' => $expiry,
    ]], 201)]);

    try {
        lmsEightService()->createLoginUrl('nc1', null, 'req');
        $this->fail('Expected invalid expiry to refuse issuance.');
    } catch (UnrecoverableProvisioningException $exception) {
        expect($exception->metaData)->toBe(['errorcode' => 'invalid_sso_expiry']);
    }
})->with([
    'missing'    => [null],
    'relative'   => ['tomorrow'],
    'tz absent'  => ['2026-12-04T12:31:00'],
    'impossible' => ['2027-02-31T12:31:00Z'],
    'expired'    => ['2026-12-04T12:29:00Z'],
]);

it('honors an HTTP-date retry delay', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04T12:30:00Z'));
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => 'Fri, 04 Dec 2026 12:30:42 GMT'])]);

    try {
        lmsEightService()->listActiveCourses('nc1', 'req');
        $this->fail('Expected a recoverable provisioning failure.');
    } catch (RecoverableProvisioningException $exception) {
        expect($exception->metaData['retry_after'])->toBe(42);
    }
});

it('keeps API-key buckets separate when the first key is exhausted', function (): void {
    Http::fake();
    for ($i = 0; $i < LmsEightService::RATE_LIMIT_PER_MINUTE; $i++) {
        RateLimiter::hit(lmsEightTestBucket('test-key'), 60);
    }

    expect(fn () => lmsEightService()->listActiveCourses('nc1', 'req'))->toThrow(RecoverableProvisioningException::class);
    lmsEightService(['api_key' => 'other-key'])->listActiveCourses('nc1', 'req');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer other-key'));
});

it('defers without spending a token while another worker reserves the budget', function (): void {
    Http::fake();
    $bucket = lmsEightTestBucket('test-key');
    $client = lmsEightService();
    $lock   = Cache::store(config('cache.limiter'))->lock($bucket.':reserve', 5);
    expect($lock->get())->toBeTrue();

    try {
        $client->listActiveCourses('nc1', 'req');
        $this->fail('Expected a recoverable reservation delay.');
    } catch (RecoverableProvisioningException $exception) {
        expect($exception->metaData['retry_after'])->toBe(1);
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }

    $client->listActiveCourses('nc1', 'req');
    expect(RateLimiter::attempts($bucket))->toBe(1);
    Http::assertSentCount(1);
});
