<?php

declare(strict_types=1);

return [
    'gateways' => [
        'ippanel' => [
            'label' => 'IPPanel',
        ],
        'navaphone' => [
            'label' => 'Navatel',
        ],
    ],

    'notifications' => [
        'otp' => [
            'label' => 'OTP Login Code',
        ],
        'refund_completed' => [
            'label' => 'Refund Approved',
        ],
        'order_paid' => [
            'label' => 'Order Paid',
        ],
        'enrollment_ready' => [
            'label' => 'Enrollment Access Ready',
        ],
        'order_registered' => [
            'label' => 'Order registered',
        ],
        'order_completed' => [
            'label' => 'Order Confirmed',
        ],
        'wallet_topup' => [
            'label' => 'Wallet Top-up',
        ],
        'wallet_campaign_credited' => [
            'label' => 'Wallet Campaign Credit',
        ],
        'provisioning_delayed' => [
            'label' => 'Access Setup Delayed',
        ],
        'access_expiring' => [
            'label' => 'Access Expiring Soon',
        ],
    ],

    'delivery' => [
        'instant' => 'Instant (template or service number)',
        'bulk'    => 'Bulk (may take up to an hour)',
    ],

    'fields' => [
        'enabled'      => 'Enabled',
        'label'        => 'Label',
        'from'         => 'Sender Number',
        'pattern_from' => 'Template SMS Sender (Service Number)',
        'text_from'    => 'Text/Bulk SMS Sender',
        'api_key'      => 'API Key',
        'sandbox'      => 'Test Mode',
        'pattern_code' => 'Pattern Code',
    ],

    'test_message' => 'Test text message for :option',

    'errors' => [
        'test_gateway_missing'        => 'No active SMS gateway is available to send a test message.',
        'test_pattern_missing'        => 'No template code is set for ":option". Save a template code first.',
        'enable_requires_api_key'     => 'An API key must be stored before the SMS gateway can be enabled.',
        'unknown_notification_option' => 'The notification option ":option" is not recognized.',
        'test_provider_unsupported'   => 'This SMS gateway does not support free-text sending; configure a pattern code for this option.',
        'navatel_unauthorized'        => 'Navatel rejected the API key or this IP is not allowed (401).',
        'navatel_forbidden'           => 'This key is not allowed to use the Navatel API (403).',
    ],
];
