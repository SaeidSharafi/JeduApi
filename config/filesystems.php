<?php

declare(strict_types=1);

$s3 = [
    'driver'                    => 's3',
    'key'                       => env('AWS_ACCESS_KEY_ID'),
    'secret'                    => env('AWS_SECRET_ACCESS_KEY'),
    'region'                    => env('AWS_DEFAULT_REGION'),
    'bucket'                    => env('AWS_BUCKET'),
    'url'                       => env('AWS_URL'),
    'endpoint'                  => env('AWS_ENDPOINT'),
    'use_path_style_endpoint'   => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'throw'                     => false,
    'report'                    => false,
    'temporary_url_expiry_days' => (int) env('TEMPORARY_URL_EXPIRY_DAYS', 7),
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root'   => storage_path('app/private'),
            // Served through controllers (paid downloads, private files), so the
            // framework's signed /storage route is disabled: that path belongs
            // to PublicMediaController and the public disk.
            'serve'      => false,
            'visibility' => 'private',
            'throw'      => false,
            'report'     => false,
        ],

        'public' => [
            'driver'     => 'local',
            'root'       => storage_path('app/public'),
            'url'        => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw'      => false,
            'report'     => false,
        ],

        'e2e' => [
            'driver' => 'local',
            'root'   => env('E2E_STORAGE_PATH', storage_path('app/e2e')),
            'throw'  => true,
            'report' => true,
        ],

        's3' => $s3 + ['visibility' => 'private'],

        // Anonymous read comes from a bucket policy scoped to the public prefix
        // (`Principal: "*"`, resource `arn:aws:s3:::bucket/public/*`), which is
        // how SeaweedFS exposes public media without exposing private objects.
        // AWS_PUBLIC_BUCKET is optional for providers that need a dedicated
        // public bucket instead of a prefix policy.
        's3-public' => [
            'root'   => env('AWS_PUBLIC_PREFIX', 'public'),
            'bucket' => env('AWS_PUBLIC_BUCKET', env('AWS_BUCKET')),
            // Same-origin: the storefront and the admin panel address public
            // files through /storage, which PublicMediaController serves from
            // this disk, so no object-storage host is baked into a build.
            'url'        => env('AWS_PUBLIC_URL') ?: mb_rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
        ] + $s3,

        's3-private' => [
            'root'       => env('AWS_PRIVATE_PREFIX', 'private'),
            'bucket'     => env('AWS_PRIVATE_BUCKET', env('AWS_BUCKET')),
            'url'        => null,
            'visibility' => 'private',
        ] + $s3,

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
