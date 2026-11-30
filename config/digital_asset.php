<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Digital asset download library
    |--------------------------------------------------------------------------
    |
    | Admins can attach an already-uploaded file to a DigitalAsset instead of
    | uploading it through the API, so large downloads never pass through PHP.
    | The picker only browses the configured private disk (public disks are
    | refused) and never returns storage URLs or credentials.
    |
    | `ignore` matches directory or file names at any depth, so internal folders
    | such as "imports" stay out of the picker. The block list always rejects
    | script and executable extensions regardless of what is on disk.
    |
    */

    'download_library' => [
        'disk'   => env('DIGITAL_ASSET_DOWNLOAD_DISK', env('MEDIABLE_PRIVATE_DISK', 'local')),
        'path'   => mb_trim((string) env('DIGITAL_ASSET_DOWNLOAD_PATH', ''), '/'),
        'ignore' => array_values(array_filter(
            array_map(
                static fn (string $entry): string => mb_trim($entry),
                explode(',', (string) env('DIGITAL_ASSET_DOWNLOAD_IGNORE', 'imports'))
            ),
            static fn (string $entry): bool => $entry !== ''
        )),
        'per_page'           => (int) env('DIGITAL_ASSET_DOWNLOAD_PER_PAGE', 20),
        'max_per_page'       => 100,
        'max_files'          => 20_000,
        'max_size_bytes'     => 2_000_000_000,
        'blocked_extensions' => [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
            'exe', 'com', 'bat', 'cmd', 'sh', 'bash', 'cgi', 'js', 'mjs',
            'html', 'htm', 'htaccess',
        ],
    ],

];
