<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Active SMS Gateway
    |--------------------------------------------------------------------------
    |
    | Exactly one gateway may be enabled at a time; the admin save enforces it.
    | The single enabled gateway is active. `active` is only the fallback used
    | to attribute skipped attempts while no gateway is enabled; `SmsManager`
    | refuses to send when more than one gateway is enabled instead of guessing
    | or failing over.
    |
    */

    'active' => env('SMS_ACTIVE_GATEWAY', 'ippanel'),

    /*
    |--------------------------------------------------------------------------
    | SMS Gateways
    |--------------------------------------------------------------------------
    |
    | Defaults for the admin-editable SMS gateway settings. A value is used when
    | no database setting row exists yet, so a never-saved gateway still renders
    | a complete form. `label` holds a translation key rather than a translated
    | string, so `config:cache` cannot freeze a locale into the response.
    |
    | `service_line` declares whether this account has a transactional line that
    | accepts free text; only then may it deliver an `instant` option without a
    | pattern. Capabilities belong to the account, not to the vendor.
    |
    */

    'gateways' => [
        'ippanel' => [
            'enabled'      => (bool) env('SMS_IPPANEL_ENABLED', true),
            'label'        => 'sms.gateways.ippanel.label',
            'from'         => env('IPPANEL_FROM', '1000'),
            'pattern_from' => env('IPPANEL_PATTERN_FROM'),
            'text_from'    => env('IPPANEL_TEXT_FROM'),
            'api_key'      => env('IPPANEL_API_KEY'),
            'sandbox'      => (bool) env('IPPANEL_SANDBOX', false),
            'service_line' => (bool) env('SMS_IPPANEL_SERVICE_LINE', false),
        ],
        'navaphone' => [
            'enabled'      => (bool) env('SMS_NAVAPHONE_ENABLED', false),
            'label'        => 'sms.gateways.navaphone.label',
            'from'         => env('NAVAPHONE_FROM', ''),
            'pattern_from' => env('NAVAPHONE_PATTERN_FROM'),
            'text_from'    => env('NAVAPHONE_TEXT_FROM'),
            'api_key'      => env('NAVAPHONE_API_KEY'),
            'sandbox'      => (bool) env('NAVAPHONE_SANDBOX', false),
            'service_line' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS Notification Options
    |--------------------------------------------------------------------------
    |
    | Defaults for the admin-editable transactional notification options. A
    | stored `SettingKeyEnum::SMS_NOTIFICATIONS` row wins per option field, so a
    | never-saved option still resolves a complete set of fields from here.
    |
    | `delivery` is the business promise (`instant` or `bulk`) and `pattern_code`
    | is the single approved template for the option. Only one provider is
    | enabled at a time, so switching providers means re-entering codes.
    |
    */

    'notifications' => [
        'otp' => [
            'enabled'       => (bool) env('SMS_OTP_ENABLED', true),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_OTP_PATTERN', 'mdoe1j1587'),
            'text_template' => null,
        ],
        'refund_completed' => [
            'enabled'       => (bool) env('SMS_REFUND_ENABLED', true),
            'delivery'      => 'bulk',
            'pattern_code'  => (string) env('SMS_REFUND_PATTERN', ''),
            'text_template' => null,
        ],
        'order_paid' => [
            'enabled'       => (bool) env('SMS_ORDER_PAID_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_ORDER_PAID_PATTERN', ''),
            'text_template' => null,
        ],
        'order_registered' => [
            'enabled'       => (bool) env('SMS_ORDER_REGISTERED_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_ORDER_REGISTERED_PATTERN', ''),
            'text_template' => null,
        ],
        'order_completed' => [
            'enabled'       => (bool) env('SMS_ORDER_COMPLETED_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_ORDER_COMPLETED_PATTERN', ''),
            'text_template' => null,
        ],
        'enrollment_ready' => [
            'enabled'       => (bool) env('SMS_ENROLLMENT_READY_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_ENROLLMENT_READY_PATTERN', ''),
            'text_template' => null,
        ],
        'wallet_topup' => [
            'enabled'       => (bool) env('SMS_WALLET_TOPUP_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_WALLET_TOPUP_PATTERN', ''),
            'text_template' => null,
        ],
        'wallet_campaign_credited' => [
            'enabled'       => (bool) env('SMS_WALLET_CREDITED_ENABLED', false),
            'delivery'      => 'bulk',
            'pattern_code'  => (string) env('SMS_WALLET_CREDITED_PATTERN', ''),
            'text_template' => null,
        ],
        'provisioning_delayed' => [
            'enabled'       => (bool) env('SMS_PROVISIONING_DELAYED_ENABLED', false),
            'delivery'      => 'instant',
            'pattern_code'  => (string) env('SMS_PROVISIONING_DELAYED_PATTERN', ''),
            'text_template' => null,
        ],
        'access_expiring' => [
            'enabled'       => (bool) env('SMS_ACCESS_EXPIRING_ENABLED', false),
            'delivery'      => 'bulk',
            'pattern_code'  => (string) env('SMS_ACCESS_EXPIRING_PATTERN', ''),
            'text_template' => null,
        ],
    ],

];
