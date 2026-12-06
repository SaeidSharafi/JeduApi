<?php

declare(strict_types=1);

return [
    'providers' => [
        'ims' => [
            'label' => 'IMS',
        ],
        'moodle' => [
            'label' => 'Moodle',
        ],
        'lms_eight' => [
            'label' => 'LMS Eight',
        ],
        'spotplayer' => [
            'label' => 'SpotPlayer',
        ],
        'skyroom' => [
            'label' => 'Skyroom',
        ],
        'niliroom' => [
            'label' => 'Niliroom',
        ],
    ],

    'fields' => [
        'enabled'                       => 'Enabled',
        'base_url'                      => 'Service URL',
        'endpoint'                      => 'Service URL',
        'api_key'                       => 'API Key',
        'origin'                        => 'Request Origin',
        'api_token'                     => 'API Token',
        'service_token'                 => 'Service Token',
        'login_token'                   => 'Login Token',
        'default_role_id'               => 'Default Role ID',
        'default_login_redirect_script' => 'Login Redirect Path',
        'sandbox'                       => 'Test Mode',
        'timeout'                       => 'Timeout (seconds)',
    ],

    'errors' => [
        'enable_requires_field' => 'The ":field" field must be filled before this provider can be enabled.',
    ],
];
