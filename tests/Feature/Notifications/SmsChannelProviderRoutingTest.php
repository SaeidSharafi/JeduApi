<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\Sms\SmsNotificationOptionEnum;
use App\Enums\System\OtpType;
use App\Events\OtpPrepared;
use App\Models\SmsLog;
use App\Models\User;
use App\Notifications\Auth\OtpSmsNotification;
use App\Notifications\SmsChannel;
use App\Notifications\SmsMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

mutates(SmsChannel::class);

beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->notifiable = User::factory()->create(['phone' => '09123456789']);
    $this->otpEvent   = new OtpPrepared(
        identifier: $this->notifiable->phone,
        guard: 'user',
        code: '123456',
        type: OtpType::SIGNIN,
        trackingCode: 'test-tracking',
        params: [],
    );
    $this->notification = new OtpSmsNotification($this->otpEvent);

    config([
        'sms.gateways.navaphone.enabled'                  => true,
        'sms.gateways.navaphone.api_key'                  => 'navaphone-token',
        'sms.gateways.navaphone.from'                     => '982182800000',
        'sms.gateways.navaphone.sandbox'                  => false,
        'sms.gateways.navaphone.service_line'             => false,
        'sms.gateways.ippanel.enabled'                    => false,
        'sms.active'                                      => 'ippanel',
        'sms.notifications.otp.enabled'                   => true,
        'sms.notifications.otp.pattern_code'              => '4346',
        'sms.notifications.refund_completed.enabled'      => true,
        'sms.notifications.refund_completed.pattern_code' => '',
    ]);
});

it('routes OTP pattern notifications through Navaphone', function (): void {
    Http::fake([
        'https://navaphone.com/sms/api/v2/send/pattern' => Http::response(['status' => 200], 200),
    ]);

    $this->notifiable->notify($this->notification);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://navaphone.com/sms/api/v2/send/pattern'
            && $request->hasHeader('Authorization', 'navaphone-token')
            && $request['src_phone']   === '982182800000'
            && $request['template_id'] === 4346
            && $request['phone']       === $this->notifiable->phone
            && $request['parameters']  === [['name' => 'code', 'value' => '123456']];
    });
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api2.ippanel.com'));

    $smsLog = SmsLog::query()->sole();
    expect($smsLog->provider)->toBe('navaphone')
        ->and($smsLog->mechanism)->toBe('pattern')
        ->and($smsLog->status)->toBe(200);
});

it('records a pattern-missing skip instead of sending unsupported refund text', function (): void {
    Http::fake();

    $notification = new class extends Notification
    {
        public function via(object $notifiable): string
        {
            return SmsChannel::class;
        }

        public function toSms(object $notifiable): SmsMessage
        {
            return (new SmsMessage)->content('Refund done')->type('REFUND');
        }
    };

    $this->notifiable->notify($notification);

    Http::assertNothingSent();

    $smsLog = SmsLog::query()->sole();
    expect($smsLog->status)->toBe(0)
        ->and($smsLog->data)->toBe(['reason' => 'pattern_missing'])
        ->and($smsLog->provider)->toBe('navaphone');
});

it('rejects a test send for an option that has no pattern', function (): void {
    Http::fake();
    $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

    $response = $this->postJson(
        route('api.v1.admin.settings.sms-notifications.test', ['option' => 'refund_completed']),
        ['phone' => '09123456789'],
    );

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['pattern_code'])
        ->assertJsonPath('errors.pattern_code.0', __('sms.errors.test_pattern_missing', [
            'option' => SmsNotificationOptionEnum::REFUND_COMPLETED->label(),
        ]));
    Http::assertNothingSent();
});
