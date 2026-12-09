<?php

declare(strict_types=1);

return [
    'gateways' => [
        'ippanel' => [
            'label' => 'آی‌پی‌پنل',
        ],
        'navaphone' => [
            'label' => 'نواتل',
        ],
    ],

    'notifications' => [
        'otp' => [
            'label' => 'کد ورود (OTP)',
        ],
        'refund_completed' => [
            'label' => 'تأیید استرداد وجه',
        ],
        'order_paid' => [
            'label' => 'پرداخت موفق سفارش',
        ],
        'enrollment_ready' => [
            'label' => 'آماده‌سازی دسترسی آموزشی',
        ],
        'order_registered' => [
            'label' => 'ثبت سفارش',
        ],
        'order_completed' => [
            'label' => 'تأیید سفارش',
        ],
        'wallet_topup' => [
            'label' => 'شارژ کیف پول',
        ],
        'wallet_campaign_credited' => [
            'label' => 'واریز هدیه/کمپین کیف پول',
        ],
        'provisioning_delayed' => [
            'label' => 'تأخیر در آماده‌سازی دسترسی',
        ],
        'access_expiring' => [
            'label' => 'نزدیک شدن پایان دسترسی',
        ],
    ],

    'delivery' => [
        'instant' => 'فوری (پترن یا خط خدماتی)',
        'bulk'    => 'انبوه (ممکن است تا یک ساعت طول بکشد)',
    ],

    'fields' => [
        'enabled'      => 'فعال',
        'label'        => 'عنوان',
        'from'         => 'شماره فرستنده پیش‌فرض',
        'pattern_from' => 'شماره فرستنده پیامک پترن (خط خدماتی)',
        'text_from'    => 'شماره فرستنده پیامک متنی/انبوه',
        'api_key'      => 'کلید API',
        'sandbox'      => 'حالت آزمایشی',
        'pattern_code' => 'کد الگو',
    ],

    'test_message' => 'پیامک آزمایشی برای گزینه :option',

    'errors' => [
        'enable_requires_api_key'     => 'برای فعال‌سازی درگاه پیامک، ذخیره کلید API الزامی است.',
        'unknown_notification_option' => 'گزینه اطلاع‌رسانی پیامکی «:option» شناخته‌شده نیست.',
        'test_gateway_missing'        => 'هیچ درگاه پیامکی فعالی برای ارسال آزمایشی وجود ندارد.',
        'test_pattern_missing'        => 'برای «:option» کد الگو ثبت نشده است؛ ابتدا کد الگو را ذخیره کنید.',
        'test_provider_unsupported'   => 'این درگاه پیامکی ارسال متنی را پشتیبانی نمی‌کند؛ برای این گزینه کد الگو ثبت کنید.',
        'navatel_unauthorized'        => 'کلید API نواتل نامعتبر است یا این IP برای دسترسی مجاز نیست (401).',
        'navatel_forbidden'           => 'دسترسی این کلید به API نواتل مجاز نیست (403).',
    ],
];
