<?php

declare(strict_types=1);

use App\Http\Middleware\HorizonBasicAuth;
use Illuminate\Support\Str;

return [
    'name'   => env('HORIZON_NAME'),
    'domain' => env('HORIZON_DOMAIN'),
    'path'   => env('HORIZON_PATH', 'horizon'),
    // Keep Horizon metadata and supervisors on the same Redis as queued jobs.
    'use'    => env('HORIZON_CONNECTION', env('REDIS_QUEUE_CONNECTION', 'default')),
    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').(env('APP_ENV') === 'e2e' ? '_e2e_horizon:' : '_horizon:')
    ),
    'middleware' => ['web', HorizonBasicAuth::class],
    'auth'       => [
        'username' => env('HORIZON_USERNAME'),
        'password' => env('HORIZON_PASSWORD'),
    ],
    'waits' => [
        'redis:default'       => 60,
        'redis:notifications' => 60,
        'redis:provisioning'  => 60,
        'redis:media'         => 300,
    ],
    'trim' => [
        'recent'        => 60,
        'pending'       => 60,
        'completed'     => 60,
        'recent_failed' => 10080,
        'failed'        => 10080,
        'monitored'     => 10080,
    ],
    'silenced'      => [],
    'silenced_tags' => [],
    'metrics'       => [
        'trim_snapshots' => [
            'job'   => 288,
            'queue' => 288,
        ],
    ],
    'fast_termination' => false,
    'memory_limit'     => 64,
    'defaults'         => [
        'supervisor-1' => [
            'connection'          => 'redis',
            'queue'               => [env('E2E_QUEUE', env('REDIS_QUEUE', env('APP_ENV') === 'e2e' ? 'e2e' : 'default'))],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses'        => 1,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 3,
            'timeout'             => 60,
            'nice'                => 0,
        ],
    ],
    'environments' => [
        'production' => [
            'supervisor-provisioning' => [
                'connection'          => 'redis',
                'queue'               => ['provisioning', 'notifications'],
                'balance'             => 'auto',
                'autoScalingStrategy' => 'time',
                'minProcesses'        => 2,
                'maxProcesses'        => (int) env('HORIZON_PROVISIONING_MAX_PROCESSES', 10),
                'tries'               => 3,
                'timeout'             => 120,
                'nice'                => 0,
            ],
            'supervisor-default' => [
                'connection'   => 'redis',
                'queue'        => ['default'],
                'balance'      => 'simple',
                'minProcesses' => 2,
                'maxProcesses' => (int) env('HORIZON_DEFAULT_MAX_PROCESSES', 5),
                'tries'        => 3,
                'timeout'      => 60,
                'nice'         => 0,
            ],
            // Image decoding only (GD needs ~4 bytes per pixel). `memory` must stay
            // below HORIZON_PHP_MEMORY_LIMIT so Horizon recycles the process between
            // jobs; `timeout` must stay below REDIS_QUEUE_RETRY_AFTER.
            'supervisor-media' => [
                'connection'   => 'redis',
                'queue'        => ['media'],
                'balance'      => 'simple',
                'minProcesses' => 1,
                'maxProcesses' => (int) env('HORIZON_MEDIA_MAX_PROCESSES', 2),
                'maxTime'      => 3600,
                'maxJobs'      => 50,
                'memory'       => (int) env('HORIZON_MEDIA_MEMORY', 192),
                'tries'        => 1,
                'timeout'      => 120,
                'nice'         => 0,
            ],
        ],
        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
                // Local runs one supervisor; it must cover every queue the app
                // dispatches to. Production splits these across supervisors.
                'queue' => ['default', 'notifications', 'provisioning', 'media'],
            ],
        ],
    ],
    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
