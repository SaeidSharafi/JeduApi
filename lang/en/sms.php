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
            'label'       => 'OTP Login Code',
            'description' => 'Sent immediately when the user requests a sign-in, sign-up or password-reset code.',
        ],
        'refund_completed' => [
            'label'       => 'Refund Approved',
            'description' => 'Sent after the refund completes (to the wallet or the bank account), once per refunded item.',
        ],
        'order_paid' => [
            'label'       => 'Order Paid',
            'description' => 'Sent after every successful online or wallet payment (prepayment and settlement included); card-to-card transfers send no SMS.',
        ],
        'enrollment_ready' => [
            'label'       => 'Enrollment Access Ready',
            'description' => 'Sent about two minutes after the courses\' access is activated, listing every purchased course in one message.',
        ],
        'order_registered' => [
            'label'       => 'Free Order Registered',
            'description' => 'Sent immediately after an order whose payable amount is zero is finalized.',
        ],
        'order_completed' => [
            'label'       => 'Order Final Confirmation',
            'description' => 'Sent once the order is completed — automatically after payment, or when an admin confirms a card-to-card receipt.',
        ],
        'wallet_topup' => [
            'label'       => 'Wallet Top-up',
            'description' => 'Sent immediately after a successful wallet top-up that increases the customer\'s balance.',
        ],
        'wallet_campaign_credited' => [
            'label'       => 'Wallet Gift Credit',
            'description' => 'Sent every time gift credit is credited (profile completion, purchase reward, birthday gift or an admin manual credit).',
        ],
        'provisioning_delayed' => [
            'label'       => 'Course Activation Delayed',
            'description' => 'If a course\'s access is still not active 60 minutes after the order completed, one follow-up SMS is sent.',
        ],
        'access_expiring' => [
            'label'       => 'Access Expiry Reminder',
            'description' => 'Sent once a day at 09:00 for courses with 30 or 7 days left until access ends.',
        ],
    ],

    'variables' => [
        'code'     => ['label' => 'Verification code'],
        'name'     => ['label' => 'Customer full name'],
        'order_id' => ['label' => 'Order number'],
        'amount'   => ['label' => 'Amount (rials)'],
        'course'   => ['label' => 'Course name'],
        'days'     => ['label' => 'Days left until access ends'],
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

    'errors' => [
        'test_gateway_missing'        => 'No active SMS gateway is available to send a test message.',
        'test_pattern_missing'        => 'No template code is set for ":option". Save a template code first.',
        'enable_requires_api_key'     => 'An API key must be stored before the SMS gateway can be enabled.',
        'unknown_notification_option' => 'The notification option ":option" is not recognized.',
        'navatel_unauthorized'        => 'Navatel rejected the API key or this IP is not allowed (401).',
        'navatel_forbidden'           => 'This key is not allowed to use the Navatel API (403).',
    ],
];
