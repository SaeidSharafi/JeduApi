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

    /*
    |--------------------------------------------------------------------------
    | Notification options
    |--------------------------------------------------------------------------
    |
    | `description` tells the panel's end user when the SMS actually leaves the
    | system, in business terms — not that the toggle exists. It is served with
    | the option, so the panel never keeps its own copy of the trigger rules.
    |
    */

    'notifications' => [
        'otp' => [
            'label'       => 'کد ورود (OTP)',
            'description' => 'بلافاصله پس از درخواست کاربر برای ورود، ثبت‌نام یا بازیابی رمز عبور ارسال می‌شود.',
        ],
        'refund_completed' => [
            'label'       => 'تأیید استرداد وجه',
            'description' => 'پس از تکمیل فرآیند بازگشت وجه (به کیف پول یا حساب بانکی) به‌ازای هر آیتم مرجوعی ارسال می‌شود.',
        ],
        'order_paid' => [
            'label'       => 'پرداخت موفق سفارش',
            'description' => 'پس از هر پرداخت موفق آنلاین یا با کیف پول (شامل پیش‌پرداخت و تسویه) ارسال می‌شود؛ در روش کارت‌به‌کارت پیامی ارسال نمی‌شود.',
        ],
        'enrollment_ready' => [
            'label'       => 'آماده‌سازی دسترسی آموزشی',
            'description' => 'حدود ۲ دقیقه پس از فعال شدن دسترسی دوره‌ها ارسال می‌شود و نام تمام دوره‌های خریداری‌شده در یک پیامک درج می‌گردد.',
        ],
        'order_registered' => [
            'label'       => 'ثبت سفارش رایگان',
            'description' => 'بلافاصله پس از ثبت نهایی سفارش‌هایی که مبلغ قابل پرداخت آن‌ها صفر است، ارسال می‌شود.',
        ],
        'order_completed' => [
            'label'       => 'تأیید نهایی سفارش',
            'description' => 'پس از تکمیل شدن سفارش (به‌صورت خودکار پس از پرداخت یا با تأیید دستی فیش کارت‌به‌کارت توسط ادمین) ارسال می‌شود.',
        ],
        'wallet_topup' => [
            'label'       => 'شارژ کیف پول',
            'description' => 'بلافاصله پس از شارژ موفق کیف پول و افزایش موجودی کاربر ارسال می‌شود.',
        ],
        'wallet_campaign_credited' => [
            'label'       => 'واریز هدیه به کیف پول',
            'description' => 'به‌ازای هر بار واریز اعتبار هدیه (تکمیل پروفایل، پاداش خرید، هدیه تولد یا شارژ دستی ادمین) ارسال می‌شود.',
        ],
        'provisioning_delayed' => [
            'label'       => 'تأخیر در فعال‌سازی دوره',
            'description' => 'اگر ۶۰ دقیقه پس از تکمیل سفارش، دسترسی دوره‌ای هنوز فعال نشده باشد، یک پیامک پیگیری ارسال می‌شود.',
        ],
        'access_expiring' => [
            'label'       => 'یادآوری پایان دسترسی',
            'description' => 'هر روز ساعت ۹ صبح، برای دوره‌هایی که ۳۰ یا ۷ روز تا پایان دسترسی آن‌ها باقی مانده، یک بار ارسال می‌شود.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pattern variables
    |--------------------------------------------------------------------------
    |
    | The label the panel shows for each placeholder an option's pattern may
    | reference. Sample values live in the option enum, so the variable list and
    | the admin test send cannot disagree.
    |
    */

    'variables' => [
        'code'     => ['label' => 'کد تأیید'],
        'name'     => ['label' => 'نام و نام خانوادگی مشتری'],
        'order_id' => ['label' => 'شماره سفارش'],
        'amount'   => ['label' => 'مبلغ (ریال)'],
        'course'   => ['label' => 'نام دوره'],
        'days'     => ['label' => 'روزهای باقی‌مانده تا پایان دسترسی'],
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

    'errors' => [
        'enable_requires_api_key'     => 'برای فعال‌سازی درگاه پیامک، ذخیره کلید API الزامی است.',
        'unknown_notification_option' => 'گزینه اطلاع‌رسانی پیامکی «:option» شناخته‌شده نیست.',
        'test_gateway_missing'        => 'هیچ درگاه پیامکی فعالی برای ارسال آزمایشی وجود ندارد.',
        'test_pattern_missing'        => 'برای «:option» کد الگو ثبت نشده است؛ ابتدا کد الگو را ذخیره کنید.',
        'navatel_unauthorized'        => 'کلید API نواتل نامعتبر است یا این IP برای دسترسی مجاز نیست (401).',
        'navatel_forbidden'           => 'دسترسی این کلید به API نواتل مجاز نیست (403).',
    ],
];
