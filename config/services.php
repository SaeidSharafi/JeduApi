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
    | The public shop API is the only unguarded surface, so it carries a request
    | ceiling. The storefront server-side renders for every visitor from
    | whatever address it runs on, so it identifies itself with
    | SHOP_STOREFRONT_SECRET instead of an address; that traffic gets a far
    | higher ceiling and is counted per guest token. An empty secret leaves the
    | header meaningless, which is the safe default.
    */
    'shop_api' => [
        'per_minute'            => (int) env('SHOP_API_RATE_LIMIT', 120),
        'storefront_per_minute' => (int) env('SHOP_API_STOREFRONT_RATE_LIMIT', 6000),
        'callback_per_minute'   => (int) env('SHOP_API_CALLBACK_RATE_LIMIT', 6000),
        'storefront_secret'     => env('SHOP_STOREFRONT_SECRET'),
    ],

];
