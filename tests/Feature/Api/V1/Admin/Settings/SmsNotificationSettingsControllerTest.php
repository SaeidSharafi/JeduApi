<?php

declare(strict_types=1);

use App\Actions\Admin\Settings\Sms\BuildSmsNotificationsAction;
use App\Actions\Admin\Settings\Sms\UpdateSmsNotificationsAction;
use App\Data\Admin\Settings\Sms\SmsNotificationOptionData;
use App\Data\Admin\Settings\Sms\UpdateSmsNotificationsData;
use App\Enums\PermissionEnum;
use App\Enums\Sms\SmsNotificationOptionEnum;
use App\Enums\System\SettingKeyEnum;
use App\Http\Controllers\Api\Admin\Settings\SmsNotificationSettingsController;
use App\Models\Setting;
use App\Rules\SmsNotificationOptionKeyRule;

mutates(
    SmsNotificationSettingsController::class,
    SmsNotificationOptionData::class,
    UpdateSmsNotificationsData::class,
    BuildSmsNotificationsAction::class,
    UpdateSmsNotificationsAction::class,
    SmsNotificationOptionEnum::class,
    SmsNotificationOptionKeyRule::class,
);

function smsNotificationUrl(string $name): string
{
    return route("api.v1.admin.settings.sms-notifications.{$name}");
}

/**
 * Path to one option field by key, resolved through the enum's declaration
 * order, so the assertions survive an option being added or reordered.
 */
function smsOptionPath(string $key, string $field = ''): string
{
    $index = array_search($key, array_column(SmsNotificationOptionEnum::cases(), 'value'), true);

    return 'data.options.'.$index.($field === '' ? '' : '.'.$field);
}

describe('index', function (): void {
    it('returns every option in a fixed order with the shared schema and configuration defaults', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);
        app()->setLocale('fa');

        $response = $this->getJson(smsNotificationUrl('index'));

        $response->assertOk()
            ->assertJsonCount(count(SmsNotificationOptionEnum::cases()), 'data.options');

        expect(array_column($response->json('data.options'), 'key'))
            ->toBe(array_column(SmsNotificationOptionEnum::cases(), 'value'));

        $response
            ->assertJsonPath(smsOptionPath('otp', 'key'), SmsNotificationOptionEnum::OTP->value)
            ->assertJsonPath(smsOptionPath('otp', 'label'), 'کد ورود (OTP)')
            ->assertJsonPath(smsOptionPath('otp', 'description'), __('sms.notifications.otp.description'))
            ->assertJsonPath(smsOptionPath('otp', 'variables'), [
                ['key' => 'code', 'label' => 'کد تأیید', 'example' => '123456'],
            ])
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => true, 'pattern_code' => 'mdoe1j1587'])
            ->assertJsonPath(smsOptionPath('otp', 'state'), ['enabled' => true, 'configured' => true, 'ready' => true])
            ->assertJsonPath(smsOptionPath('refund_completed', 'key'), SmsNotificationOptionEnum::REFUND_COMPLETED->value)
            ->assertJsonPath(smsOptionPath('refund_completed', 'label'), 'تأیید استرداد وجه')
            ->assertJsonPath(smsOptionPath('refund_completed', 'settings'), ['enabled' => true, 'pattern_code' => ''])
            ->assertJsonPath(smsOptionPath('order_paid', 'key'), SmsNotificationOptionEnum::ORDER_PAID->value)
            ->assertJsonPath(smsOptionPath('order_paid', 'label'), 'پرداخت موفق سفارش')
            ->assertJsonPath(smsOptionPath('order_registered', 'key'), SmsNotificationOptionEnum::ORDER_REGISTERED->value)
            ->assertJsonPath(smsOptionPath('order_registered', 'label'), 'ثبت سفارش رایگان')
            ->assertJsonPath(smsOptionPath('order_completed', 'key'), SmsNotificationOptionEnum::ORDER_COMPLETED->value)
            ->assertJsonPath(smsOptionPath('enrollment_ready', 'key'), SmsNotificationOptionEnum::ENROLLMENT_READY->value)
            ->assertJsonPath(smsOptionPath('wallet_topup', 'key'), SmsNotificationOptionEnum::WALLET_TOPUP->value)
            ->assertJsonPath(smsOptionPath('wallet_campaign_credited', 'key'), SmsNotificationOptionEnum::WALLET_CAMPAIGN_CREDITED->value);

        expect($response->json('data.schema'))->toBe([
            'general' => [
                ['key' => 'enabled', 'type' => 'boolean', 'label' => 'فعال', 'required' => true],
                ['key' => 'pattern_code', 'type' => 'text', 'label' => 'کد الگو', 'required' => false],
            ],
        ]);

        expect($response->json(smsOptionPath('wallet_campaign_credited', 'label')))->toBe('واریز هدیه به کیف پول');
    });

    it('reads an enabled option as ready once its pattern is stored', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);
        Setting::factory()->create([
            'key'   => SettingKeyEnum::SMS_NOTIFICATIONS->value,
            'value' => [
                'refund_completed' => ['enabled' => true, 'pattern_code' => 'refund-pattern'],
            ],
            'type'  => 'json',
            'group' => 'sms',
        ]);

        $response = $this->getJson(smsNotificationUrl('index'));

        $response->assertOk()
            ->assertJsonPath(smsOptionPath('refund_completed', 'settings'), ['enabled' => true, 'pattern_code' => 'refund-pattern'])
            ->assertJsonPath(smsOptionPath('refund_completed', 'state'), ['enabled' => true, 'configured' => true, 'ready' => true]);
    });

    it('reports an enabled option without its required pattern as not ready', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);
        Setting::factory()->create([
            'key'   => SettingKeyEnum::SMS_NOTIFICATIONS->value,
            'value' => [
                'otp' => ['enabled' => true, 'pattern_code' => ''],
            ],
            'type'  => 'json',
            'group' => 'sms',
        ]);

        $response = $this->getJson(smsNotificationUrl('index'));

        $response->assertOk()
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => true, 'pattern_code' => ''])
            ->assertJsonPath(smsOptionPath('otp', 'state'), ['enabled' => true, 'configured' => false, 'ready' => false])
            ->assertJsonPath(smsOptionPath('refund_completed', 'settings.enabled'), true);
    });

    it('reports every option as unconfigured without its pattern and lists the pattern variables', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);
        app()->setLocale('fa');

        $response = $this->getJson(smsNotificationUrl('index'));

        $response->assertOk()
            ->assertJsonPath(smsOptionPath('refund_completed', 'state'), ['enabled' => true, 'configured' => false, 'ready' => false])
            ->assertJsonPath(smsOptionPath('wallet_campaign_credited', 'state'), ['enabled' => false, 'configured' => false, 'ready' => false])
            ->assertJsonPath(smsOptionPath('access_expiring', 'state'), ['enabled' => false, 'configured' => false, 'ready' => false])
            ->assertJsonPath(smsOptionPath('access_expiring', 'variables'), [
                ['key' => 'name', 'label' => 'نام و نام خانوادگی مشتری', 'example' => 'مشتری نمونه'],
                ['key' => 'course', 'label' => 'نام دوره', 'example' => 'دوره نمونه'],
                ['key' => 'days', 'label' => 'روزهای باقی‌مانده تا پایان دسترسی', 'example' => 7],
            ]);
    });

    it('returns stored option values over the configuration defaults and drops unknown stored keys', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);
        Setting::factory()->smsNotifications()->create();

        $response = $this->getJson(smsNotificationUrl('index'));

        $response->assertOk()
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => false, 'pattern_code' => 'stored-otp-pattern'])
            ->assertJsonPath(smsOptionPath('order_paid', 'settings'), ['enabled' => true, 'pattern_code' => ''])
            ->assertJsonPath(smsOptionPath('order_registered', 'settings.enabled'), false);

        expect($response->json(smsOptionPath('order_paid', 'settings')))->not->toHaveKey('log_type');
    });

    it('returns 401 when unauthenticated', function (): void {
        $this->getJson(smsNotificationUrl('index'))->assertUnauthorized();
    });

    it('returns 403 without the settings view permission', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->getJson(smsNotificationUrl('index'))->assertForbidden();
    });
});

describe('update', function (): void {
    it('stores the submitted options and returns the full read payload', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $response = $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp'              => ['enabled' => true, 'pattern_code' => 'new-otp-pattern'],
                'refund_completed' => ['enabled' => false, 'pattern_code' => 'refund-pattern'],
            ],
        ]);

        $response->assertOk()
            ->assertJsonCount(count(SmsNotificationOptionEnum::cases()), 'data.options')
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => true, 'pattern_code' => 'new-otp-pattern'])
            ->assertJsonPath(smsOptionPath('refund_completed', 'settings'), ['enabled' => false, 'pattern_code' => 'refund-pattern'])
            ->assertJsonPath(smsOptionPath('order_paid', 'settings'), ['enabled' => false, 'pattern_code' => ''])
            ->assertJsonPath('data.schema.general.0.key', 'enabled')
            ->assertJsonPath('data.schema.general.1.key', 'pattern_code');

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value)->toBe([
            'otp'              => ['enabled' => true, 'pattern_code' => 'new-otp-pattern'],
            'refund_completed' => ['enabled' => false, 'pattern_code' => 'refund-pattern'],
        ])
            ->and($stored->group)->toBe('sms');
    });

    it('leaves an omitted option untouched', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);
        Setting::factory()->smsNotifications()->create();

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'order_paid' => ['enabled' => false, 'pattern_code' => 'order-pattern'],
            ],
        ])->assertOk()
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => false, 'pattern_code' => 'stored-otp-pattern'])
            ->assertJsonPath(smsOptionPath('order_paid', 'settings'), ['enabled' => false, 'pattern_code' => 'order-pattern']);

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value['otp'])->toBe(['enabled' => false, 'pattern_code' => 'stored-otp-pattern'])
            ->and($stored->value['order_paid'])->toBe(['enabled' => false, 'pattern_code' => 'order-pattern']);
    });

    it('drops unknown stored sub-keys from an untouched option when saving another option', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);
        Setting::factory()->smsNotifications()->create();

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => true, 'pattern_code' => 'otp-pattern'],
            ],
        ])->assertOk();

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value['order_paid'])->toBe(['enabled' => true, 'pattern_code' => '']);
    });

    it('keeps the stored pattern code when an option is disabled with an empty value', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);
        Setting::factory()->create([
            'key'   => SettingKeyEnum::SMS_NOTIFICATIONS->value,
            'value' => [
                'otp' => ['enabled' => true, 'pattern_code' => 'stored-otp-pattern'],
            ],
            'type'  => 'json',
            'group' => 'sms',
        ]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => false, 'pattern_code' => ''],
            ],
        ])->assertOk()
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => false, 'pattern_code' => 'stored-otp-pattern']);

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value['otp'])->toBe(['enabled' => false, 'pattern_code' => 'stored-otp-pattern']);
    });

    it('keeps the configuration pattern code when a never-saved option is disabled with an empty value', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => false, 'pattern_code' => ''],
            ],
        ])->assertOk();

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value['otp'])->toBe(['enabled' => false, 'pattern_code' => 'mdoe1j1587']);
    });

    it('saves an enabled option with an empty pattern code as not ready', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);
        Setting::factory()->smsNotifications()->create();

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => true, 'pattern_code' => ''],
            ],
        ])->assertOk()
            ->assertJsonPath(smsOptionPath('otp', 'settings'), ['enabled' => true, 'pattern_code' => ''])
            ->assertJsonPath(smsOptionPath('otp', 'state'), ['enabled' => true, 'configured' => false, 'ready' => false]);
    });

    it('ignores unknown sub-keys inside a provided option and does not persist them', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => true, 'pattern_code' => 'otp-pattern', 'log_type' => 'OTP', 'wired' => true],
            ],
        ])->assertOk();

        $stored = Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->firstOrFail();

        expect($stored->value['otp'])->toBe(['enabled' => true, 'pattern_code' => 'otp-pattern']);
    });

    it('rejects a provided option missing its pattern code field', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => true],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.otp.pattern_code']);

        expect(Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->exists())->toBeFalse();
    });

    it('rejects a provided option missing its enabled field', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['pattern_code' => 'otp-pattern'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.otp.enabled']);
    });

    it('rejects a non boolean enabled field', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => 'yes', 'pattern_code' => 'otp-pattern'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.otp.enabled']);
    });

    it('rejects a non string pattern code', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => true, 'pattern_code' => ['nested']],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.otp.pattern_code']);
    });

    it('rejects an unknown option key', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp'   => ['enabled' => true, 'pattern_code' => 'otp-pattern'],
                'bogus' => ['enabled' => true, 'pattern_code' => 'bogus-pattern'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options'])
            ->assertJsonPath('errors.options.0', __('sms.errors.unknown_notification_option', ['option' => 'bogus']));

        expect(Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->exists())->toBeFalse();
    });

    it('rejects a missing options map', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);
    });

    it('rejects a non array options map', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), ['options' => 'otp'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);
    });

    it('rejects an option that is not an object', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_UPDATE->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => 'otp-pattern',
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.otp']);

        expect(Setting::where('key', SettingKeyEnum::SMS_NOTIFICATIONS->value)->exists())->toBeFalse();
    });

    it('returns 403 without the settings update permission', function (): void {
        $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);

        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => false, 'pattern_code' => ''],
            ],
        ])->assertForbidden();
    });

    it('returns 401 when unauthenticated', function (): void {
        $this->putJson(smsNotificationUrl('update'), [
            'options' => [
                'otp' => ['enabled' => false, 'pattern_code' => ''],
            ],
        ])->assertUnauthorized();
    });
});
