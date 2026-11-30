<?php

declare(strict_types=1);

return [
    'simulator' => [
        'enabled'           => env('PAYMENT_SIMULATOR_ENABLED', false),
        'base_url'          => env('PAYMENT_SIMULATOR_URL', 'http://payment-simulator'),
        'secret'            => env('PAYMENT_SIMULATOR_SECRET'),
        'initiate_path'     => env('PAYMENT_SIMULATOR_INITIATE_PATH', '/api/v1/attempts'),
        'timeout'           => (int) env('PAYMENT_SIMULATOR_TIMEOUT', 10),
        'max_delay_seconds' => 15,
        'label'             => 'E2E Payment Simulator',
        'description'       => 'Browser-facing payment simulator for E2E tests.',
        'icon'              => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment Gateway Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for various payment gateways used in the application.
    |
    */

    'mellat' => [
        'enabled'              => true,
        'shop_enabled'         => true,
        'wallet_topup_enabled' => true,
        'label'                => 'درگاه ملت',
        'description'          => null,
        'icon'                 => null,

        'ims_bank_account_number' => env('MELLAT_IMS_BANK_ACCOUNT_NUMBER'),
        'server_url'              => env('MELLAT_SERVER_URL', 'https://bpm.shaparak.ir/pgwchannel/services/pgw?wsdl'),
        'gateway_url'             => env('MELLAT_GATEWAY_URL', 'https://bpm.shaparak.ir/pgwchannel/startpay.mellat'),
        'callback_url'            => env('MELLAT_CALLBACK_URL', env('APP_URL').'/api/v1/shop/payment/gateway/callback'),
        'test_server_url'         => env('MELLAT_TEST_SERVER_URL',
            'https://sandbox.banktest.ir/mellat/bpm.shaparak.ir/pgwchannel/services/pgw?wsdl'),
        'test_gateway_url' => env('MELLAT_TEST_GATEWAY_URL',
            'https://sandbox.banktest.ir/mellat/bpm.shaparak.ir/pgwchannel/startpay.mellat'),
        'config' => [
            'terminal_id' => env('MELLAT_TERMINAL_ID'),
            'payer_id'    => env('MELLAT_PAYER_ID', 0),
            'username'    => env('MELLAT_USERNAME'),
            'password'    => env('MELLAT_PASSWORD'),
            'test_mode'   => env('MELLAT_TEST_MODE', false),
        ],
    ],

    'acecr' => [
        'enabled'              => false,
        'shop_enabled'         => false,
        'wallet_topup_enabled' => false,
        'label'                => 'درگاه جهاد دانشگاهی (REST)',
        'description'          => null,
        'icon'                 => null,
    ],

    'acecr_legacy' => [
        'enabled'              => false,
        'shop_enabled'         => false,
        'wallet_topup_enabled' => false,
        'label'                => 'درگاه جهاد دانشگاهی (قدیمی)',
        'description'          => null,
        'icon'                 => null,
        'server_url'           => 'https://pay.acecr.ac.ir/Mellat',
        'gateway_url'          => 'https://bpm.shaparak.ir/pgwchannel/startpay.mellat',
        'additional_data'      => 'qazvin.jdereg.ir',
        'config'               => [
            'terminal_id'     => null,
            'additional_data' => 'qazvin.jdereg.ir',
        ],
    ],

    // Deployment defaults; kept separate from the config exposed in admin settings.
    'acecr_rest' => [
        'api_url'        => env('ACECR_REST_API_URL', 'https://pay.acecr.ac.ir/api/v1'),
        'api_key'        => env('ACECR_REST_API_KEY'),
        'api_secret'     => env('ACECR_REST_API_SECRET'),
        'webhook_secret' => env('ACECR_REST_WEBHOOK_SECRET'),
    ],

    'bank_transfer' => [
        'enabled'                 => true,
        'shop_enabled'            => true,
        'wallet_topup_enabled'    => false,
        'label'                   => 'انتقال بانکی',
        'description'             => null,
        'icon'                    => null,
        'ims_bank_account_number' => env('BANK_TRANSFER_IMS_BANK_ACCOUNT_NUMBER'),
    ],

    'wallet' => [
        'enabled'                 => true,
        'shop_enabled'            => true,
        'wallet_topup_enabled'    => false,
        'label'                   => 'کیف پول',
        'description'             => null,
        'icon'                    => null,
        'ims_bank_account_number' => env('WALLET_IMS_BANK_ACCOUNT_NUMBER'),
    ],

    'digipay' => [
        'enabled'              => true,
        'shop_enabled'         => true,
        'wallet_topup_enabled' => true,
        'label'                => 'دیجی‌پی',
        'description'          => null,
        'icon'                 => null,
        'allow_partial_refund' => env('DIGIPAY_ALLOW_PARTIAL_REFUND', false),
        'config'               => [
            'client_id'     => env('DIGIPAY_CLIENT_ID'),
            'client_secret' => env('DIGIPAY_CLIENT_SECRET'),
            'username'      => env('DIGIPAY_USERNAME'),
            'password'      => env('DIGIPAY_PASSWORD'),
            'sandbox_mode'  => (bool) env('DIGIPAY_SANDBOX_MODE', false),
        ],
        'endpoints' => [
            'production' => [
                'base_url' => 'https://api.mydigipay.com',
                'web_url'  => 'https://app.mydigipay.ir',
            ],
            'sandbox' => [
                'base_url' => 'https://uat.mydigipay.info',
                'web_url'  => 'https://uatweb.mydigipay.info',
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | API Paths
        |--------------------------------------------------------------------------
        */
        'paths' => [
            'oauth_token' => '/digipay/api/oauth/token',
            'ticket'      => '/digipay/api/tickets/business',
            'verify'      => '/digipay/api/purchases/verify',
            'reverse'     => '/digipay/api/reverse',
            'deliver'     => '/digipay/api/purchases/deliver',
            'refund'      => '/digipay/api/refunds',
        ],

        /*
        |--------------------------------------------------------------------------
        | Request Configuration
        |--------------------------------------------------------------------------
        */
        'timeout'     => env('DIGIPAY_TIMEOUT', 30),
        'retry_times' => env('DIGIPAY_RETRY_TIMES', 2),
        'retry_delay' => env('DIGIPAY_RETRY_DELAY', 500),

        /*
        |--------------------------------------------------------------------------
        | Default API Version
        |--------------------------------------------------------------------------
        */
        'default_api_version' => '2022-02-02',

        /*
        |--------------------------------------------------------------------------
        | Gateway Types (for preferredGateway)
        |--------------------------------------------------------------------------
        */
        'gateway_types' => [
            'wallet' => 0,
            'ipg'    => 2,
            'credit' => 5,
            'bnpl'   => 13,
        ],

        /*
        |--------------------------------------------------------------------------
        | Ticket Type for UPG
        |--------------------------------------------------------------------------
        */
        'ticket_type' => 11,

        /*
        |--------------------------------------------------------------------------
        | Logging Configuration
        |--------------------------------------------------------------------------
        */
        'logging' => [
            'enabled'          => env('DIGIPAY_LOGGING', true),
            'channel'          => env('DIGIPAY_LOG_CHANNEL', 'digipay'),
            'sensitive_fields' => ['client_secret', 'password', 'access_token', 'refresh_token'],
        ],

        /*
        |--------------------------------------------------------------------------
        | Token Cache Configuration
        |--------------------------------------------------------------------------
        |
        | The access token is treated as expired `buffer` seconds before the
        | `expires_in` the OAuth endpoint reports, so a token is never reused
        | after the gateway has stopped honouring it.
        |
        */
        'token_cache' => [
            'buffer' => 300, // Refresh token 5 minutes before expiry
        ],
    ],

    'redirect' => [
        'shopdomain' => env('FRONTEND_SHOP_DOMAIN', 'http://localhost:3000'),
        'order'      => env('FRONTEND_ORDER_PAYMENT_URL', '/profile/student/financial-reports/transaction-details'),
        'topup'      => env('FRONTEND_TOPUP_PAYMENT_URL', '/profile/student/financial-reports/payment-details'),
    ],
];
