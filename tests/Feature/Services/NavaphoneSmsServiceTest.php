<?php

declare(strict_types=1);

use App\Data\Sms\PatternRef;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsSkipReasonEnum;
use App\Enums\System\SettingKeyEnum;
use App\Models\SmsLog;
use App\Services\SettingsService;
use App\Services\Sms\NavaphoneSmsService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

mutates(NavaphoneSmsService::class);

beforeEach(function (): void {
    Http::preventStrayRequests();

    config([
        'sms.gateways.navaphone.enabled'      => true,
        'sms.gateways.navaphone.api_key'      => 'test-api-key',
        'sms.gateways.navaphone.from'         => '982182800000',
        'sms.gateways.navaphone.pattern_from' => '',
        'sms.gateways.navaphone.sandbox'      => false,
    ]);
    $this->service = app(NavaphoneSmsService::class);
});

describe('Pattern SMS sending', function (): void {
    it('sends an ordered pattern request with the raw token and records success', function (): void {
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response([
                'data'    => null,
                'message' => 'OK',
                'status'  => 200,
            ], 200),
        ]);

        $result = $this->service->sendPatternMessage(
            new PatternRef(' 42 ', ['first', 'second']),
            ['first' => 12, 'second' => 'Hello', 'extra' => 'ignored'],
            '09191111111',
            'LOGIN_CODE',
        );

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://navaphone.com/sms/api/v2/send/pattern'
                && $request->hasHeader('Authorization', 'test-api-key')
                && $request->data() === [
                    'src_phone'   => '982182800000',
                    'template_id' => 42,
                    'phone'       => '09191111111',
                    'parameters'  => [
                        ['name' => 'first', 'value' => '12'],
                        ['name' => 'second', 'value' => 'Hello'],
                    ],
                ]
                && ! array_key_exists('subject', $request->data());
        });

        $smsLog = SmsLog::latest()->first();
        expect($result->ok)->toBeTrue()
            ->and($result->httpStatus)->toBe(200)
            ->and($smsLog->status)->toBe(200)
            ->and($smsLog->provider)->toBe('navaphone')
            ->and($smsLog->mechanism)->toBe('pattern')
            ->and($smsLog->type)->toBe('LOGIN_CODE')
            ->and($smsLog->content)->toBe('')
            ->and($smsLog->to)->toBe('09191111111')
            ->and($smsLog->from)->toBe('982182800000')
            ->and($smsLog->provider_message_id)->toBeNull();
    });

    it('returns a business error for provider status 1007 in HTTP 200 without throwing', function (): void {
        $providerBody = ['data' => null, 'message' => 'Template missing', 'status' => 1007];
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response($providerBody, 200),
        ]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        $smsLog = SmsLog::latest()->first();
        expect($result->ok)->toBeFalse()
            ->and($result->error)->toBe('Template missing')
            ->and($result->httpStatus)->toBe(200)
            ->and($smsLog->status)->toBe(1007)
            ->and($smsLog->data)->toEqual($providerBody);
    });

    it('fails a successful HTTP response that lacks the provider status envelope', function (): void {
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200),
        ]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        expect($result->ok)->toBeFalse()
            ->and($result->error)->toBe('unexpected provider response')
            ->and(SmsLog::query()->count())->toBe(1);
    });

    it('returns an actionable failure for authentication rejections', function (int $status, string $translationKey): void {
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response('Unauthorized', $status),
        ]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        expect($result->ok)->toBeFalse()
            ->and($result->httpStatus)->toBe($status)
            ->and($result->error)->toBe(__('sms.errors.'.$translationKey))
            ->and(SmsLog::latest()->first()->status)->toBe($status);
    })->with([
        '401 unauthorized' => [401, 'navatel_unauthorized'],
        '403 forbidden'    => [403, 'navatel_forbidden'],
    ]);

    it('throws on HTTP 500 after logging the HTTP status', function (): void {
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response(['message' => 'failed'], 500),
        ]);

        expect(fn () => $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP'))
            ->toThrow(RequestException::class);

        $smsLog = SmsLog::latest()->first();
        expect($smsLog->status)->toBe(500)
            ->and($smsLog->data)->toBe(['message' => 'failed']);
    });

    it('simulates successful pattern sends in sandbox mode', function (): void {
        config(['sms.gateways.navaphone.sandbox' => true]);
        Http::fake(['navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200)]);

        $result = $this->service->sendPatternMessage(
            new PatternRef('42', ['code']),
            ['code' => 123],
            '09191111111',
            'OTP',
        );

        Http::assertNothingSent();
        $smsLog = SmsLog::latest()->first();
        expect($result->ok)->toBeTrue()
            ->and($result->providerMessageId)->toStartWith('Sandbox_')
            ->and($smsLog->status)->toBe(200)
            ->and($smsLog->data)->toMatchArray([
                'template_id' => 42,
                'parameters'  => [['name' => 'code', 'value' => '123']],
            ])
            ->and($smsLog->data['message_id'])->toStartWith('Sandbox_');
    });

    it('skips an invalid non-integer pattern before calling the provider', function (): void {
        Http::fake(['navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200)]);

        $result = $this->service->sendPatternMessage(new PatternRef('template-42'), [], '09191111111', 'OTP');

        Http::assertNothingSent();
        $smsLog = SmsLog::latest()->first();
        expect($result->skipped)->toBeTrue()
            ->and($result->error)->toBe('invalid_pattern')
            ->and($smsLog->status)->toBe(SmsLog::STATUS_SKIPPED)
            ->and($smsLog->data)->toBe(['reason' => 'invalid_pattern'])
            ->and($smsLog->from)->toBe('982182800000');
    });
});

describe('Gateway configuration and capabilities', function (): void {
    it('reports configured only when enabled with credentials and a sender', function (array $overrides, bool $configured): void {
        config($overrides);

        expect($this->service->isConfigured())->toBe($configured);
    })->with([
        'ready gateway'    => [[], true],
        'disabled gateway' => [['sms.gateways.navaphone.enabled' => false], false],
        'missing api key'  => [['sms.gateways.navaphone.api_key' => ''], false],
        'missing sender'   => [['sms.gateways.navaphone.from' => ''], false],
    ]);

    it('skips a pattern send when the gateway is disabled', function (): void {
        config(['sms.gateways.navaphone.enabled' => false]);
        Http::fake(['navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200)]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        Http::assertNothingSent();
        $smsLog = SmsLog::latest()->first();
        expect($result->skipped)->toBeTrue()
            ->and($result->error)->toBe('gateway_disabled')
            ->and($smsLog->status)->toBe(SmsLog::STATUS_SKIPPED)
            ->and($smsLog->data)->toBe(['reason' => 'gateway_disabled'])
            ->and($smsLog->content)->toBe('')
            ->and($smsLog->type)->toBe('OTP');
    });

    it('skips a pattern send when the API key is missing', function (): void {
        config(['sms.gateways.navaphone.api_key' => '']);
        Http::fake(['navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200)]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        Http::assertNothingSent();
        expect($result->skipped)->toBeTrue()
            ->and($result->error)->toBe('not_configured')
            ->and(SmsLog::latest()->first()->data)->toBe(['reason' => 'not_configured']);
    });

    it('skips a pattern send when the sender is missing', function (): void {
        config(['sms.gateways.navaphone.from' => '']);
        Http::fake(['navaphone.com/sms/api/v2/send/pattern' => Http::response([], 200)]);

        $result = $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        Http::assertNothingSent();
        $smsLog = SmsLog::latest()->first();
        expect($result->skipped)->toBeTrue()
            ->and($result->error)->toBe('not_configured')
            ->and($smsLog->data)->toBe(['reason' => 'not_configured'])
            ->and($smsLog->from)->toBe('');
    });

    it('exposes only the pattern mechanism and skips unsupported text methods', function (): void {
        $patternResult = $this->service->sendServiceText('09191111111', 'text', 'SERVICE');
        $bulkResult    = $this->service->sendBulkText('09191111111', 'text', 'BULK');

        expect($this->service->mechanisms())->toBe([SmsMechanismEnum::PATTERN])
            ->and($patternResult->skipped)->toBeTrue()
            ->and($patternResult->error)->toBe('provider_unsupported')
            ->and($bulkResult->skipped)->toBeTrue()
            ->and($bulkResult->error)->toBe('provider_unsupported');
    });

    it('uses runtime credential and sender overrides when sending a pattern', function (): void {
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response(['status' => 200], 200),
        ]);
        $this->service->setApiKey('runtime-key');
        $this->service->setFrom(123456);

        $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'runtime-key')
            && $request->data()['src_phone'] === '123456');
    });

    it('records an option skip with the resolved pattern sender without gating on gateway state', function (): void {
        config(['sms.gateways.navaphone.enabled' => false]);

        $this->service->recordSkipped('09191111111', 'content', 'OTP', SmsSkipReasonEnum::OPTION_DISABLED);

        $smsLog = SmsLog::latest()->first();
        expect($smsLog->status)->toBe(SmsLog::STATUS_SKIPPED)
            ->and($smsLog->data)->toBe(['reason' => 'option_disabled'])
            ->and($smsLog->content)->toBe('content')
            ->and($smsLog->type)->toBe('OTP')
            ->and($smsLog->from)->toBe('982182800000');
    });

    it('uses stored encrypted settings in preference to configuration defaults', function (): void {
        config([
            'sms.gateways.navaphone.api_key' => 'config-key',
            'sms.gateways.navaphone.from'    => '999999',
        ]);
        app(SettingsService::class)->set(SettingKeyEnum::SMS_NAVAPHONE, [
            'enabled'      => true,
            'api_key'      => 'stored-key',
            'from'         => '111111',
            'pattern_from' => '222222',
            'sandbox'      => false,
        ], 'json', 'sms');
        Http::fake([
            'navaphone.com/sms/api/v2/send/pattern' => Http::response(['status' => 200], 200),
        ]);

        $this->service->sendPatternMessage(new PatternRef('42'), [], '09191111111', 'OTP');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'stored-key')
            && $request->data()['src_phone'] === '222222');
        expect(app(SettingsService::class)->get(SettingKeyEnum::SMS_NAVAPHONE)['api_key'])->toBe('stored-key');
    });
});
