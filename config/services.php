<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key'    => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel'              => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'email' => [
        'use_fake_email'    => env('EMAIL_USE_FAKE_EMAIL', false),
        'fake_email_domain' => env('EMAIL_FAKE_EMAIL_DOMAIN', 'example.com'),
    ],

    'porsline' => [
        'webhook_secret' => env('PORSLINE_WEBHOOK_SECRET'),
    ],

    /*
    | The public shop API is the only unguarded surface, so it carries a
    | request ceiling. The storefront server-side rendering calls it from one
    | address for every visitor, which a per-address bucket would throttle for
    | the whole shop; those addresses get their own, much higher, ceiling and
    | are counted per guest token instead. Which addresses those are is a
    | deployment fact, so SHOP_SSR_IPS carries it (see deploy/production/
    | app.env.example); an empty list simply means no address is exempt.
    */
    'shop_api' => [
        'per_minute'          => (int) env('SHOP_API_RATE_LIMIT', 120),
        'ssr_per_minute'      => (int) env('SHOP_API_SSR_RATE_LIMIT', 6000),
        'callback_per_minute' => (int) env('SHOP_API_CALLBACK_RATE_LIMIT', 6000),
        'ssr_ips'             => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SHOP_SSR_IPS', '')),
        ))),
    ],

];
