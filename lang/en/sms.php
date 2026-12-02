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
        'wallet_campaign_credited' => [
            'label' => 'Wallet Campaign Credit',
        ],
    ],

    'fields' => [
        'enabled'      => 'Enabled',
        'label'        => 'Label',
        'from'         => 'Sender Number',
        'api_key'      => 'API Key',
        'sandbox'      => 'Test Mode',
        'pattern_code' => 'Pattern Code',
    ],

    'errors' => [
        'enable_requires_api_key'     => 'An API key must be stored before the SMS gateway can be enabled.',
        'unknown_notification_option' => 'The notification option ":option" is not recognized.',
        'test_provider_unsupported'   => 'This SMS gateway does not support free-text sending; configure a pattern code for this option.',
        'navatel_unauthorized'        => 'Navatel rejected the API key or this IP is not allowed (401).',
        'navatel_forbidden'           => 'This key is not allowed to use the Navatel API (403).',
    ],
];
