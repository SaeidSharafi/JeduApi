<?php

declare(strict_types=1);

$publicDisk  = env('MEDIABLE_DEFAULT_DISK', env('APP_ENV') === 'e2e' ? 'e2e' : 'public');
$privateDisk = env('MEDIABLE_PRIVATE_DISK', 'local');

if (! in_array($publicDisk, ['public', 'e2e', 's3-public'], true)
    || ! in_array($privateDisk, ['local', 's3-private'], true)) {
    throw new InvalidArgumentException('Media storage must use separate public and private disks.');
}

/**
 * Read a byte-valued upload limit from the environment.
 *
 * An unset or empty value falls back to the default. A non-numeric or
 * non-positive value is rejected instead of silently disabling the limit,
 * because Mediable treats `max_size = 0` as unlimited.
 */
$uploadLimit = static function (string $key, int $default): int {
    $value = env($key);

    if ($value === null || $value === '') {
        return $default;
    }

    if (! is_numeric($value) || (int) $value < 1) {
        throw new InvalidArgumentException("{$key} must be a positive number of bytes.");
    }

    return (int) $value;
};

$maxSize      = $uploadLimit('MEDIABLE_MAX_SIZE', 50 * 1024 * 1024);
$privateSize  = $uploadLimit('MEDIABLE_PRIVATE_MAX_SIZE', $maxSize);
$customerSize = $uploadLimit('MEDIABLE_CUSTOMER_MAX_SIZE', 2 * 1024 * 1024);

return [
    /*
     * The database connection name to use
     *
     * Set to `null` in order to use the default database connection
     */
    'connection_name' => null,

    /*
     * FQCN of the model to use for media
     *
     * Should extend `Plank\Mediable\Media`
     */
    'model' => Plank\Mediable\Media::class,

    /*
     * Name to be used for mediables joining table
     */
    'mediables_table' => 'mediables',

    /*
     * Filesystem disk to use if none is specified
     */
    'default_disk' => $publicDisk,

    'private_disk' => $privateDisk,

    /*
     * Filesystems that can be used for media storage
     *
     * Uploader will throw an exception if a disk not in this list is selected
     */
    'allowed_disks' => [
        'public',
        'local',
        'e2e',
        's3',
        's3-public',
        's3-private',
    ],

    /*
     * Upload size limits in bytes.
     *
     * `max_size` is the hard cap Mediable enforces on every upload and the
     * limit used by admin media and avatar uploads (default 50 MB). Private
     * file uploads use `private_max_size` (defaults to `max_size`), and
     * customer-facing forms use the smaller `customer_max_size` (default 2 MB).
     *
     * The PHP `upload_max_filesize` / `post_max_size` and the web server's
     * client body limit must stay above these values, or oversized requests
     * fail before this limit can be enforced.
     */
    'max_size'          => $maxSize,
    'private_max_size'  => $privateSize,
    'customer_max_size' => $customerSize,
    /*
     * What to do if a duplicate file is uploaded.
     *
     * Options include:
     *
     * * `'increment'`: the new file's name is given an incrementing suffix
     * * `'replace'` : the old file and media model is deleted
     * * `'error'`: an Exception is thrown
     */
    'on_duplicate' => 'increment',

    /*
     * Reject files unless both their mime and extension are recognized and both match a single aggregate type
     */
    'strict_type_checking' => false,

    /*
     * Reject files whose mime type or extension is not recognized
     * if true, files will be given a type of `'other'`
     */
    'allow_unrecognized_types' => false,

    /**
     * Prefer the client-provided MIME type over the one inferred from the file contents, if provided
     * May be slightly faster to compute, but is not guaranteed to be accurate if the source is untrusted
     */
    'prefer_client_mime_type' => false,

    /*
     * Only allow files with specific MIME type(s) to be uploaded
     * If blank, all MIME types will be allowed, unless it is forbidden by the `forbidden_mime_types` config
     */
    'allowed_mime_types' => [],

    /*
     * Reject files with specific MIME types from being uploaded
     */
    'forbidden_mime_types' => [],

    /*
     * Only allow files with specific file extension(s) to be uploaded
     * If blank, all file extensions will be allowed, unless it is forbidden by the `forbidden_extensions` config
     */
    'allowed_extensions' => [],

    /*
     * Reject files with specific file extensions from being uploaded
     * This is intended to be used as a security measure to prevent potentially executable files from being uploaded to public drives.
     * This list should include any file extension which is configured to be executable from your Apache or Nginx configuration
     *
     * These extensions are also sanitized if nested in destination filenames (script.php.jpg becomes script-php.jpg) to protect against
     * common Apache `AddHandler` and Nginx `fastcgi_split_path_info` misconfigurations
     */
    'forbidden_extensions' => [
        'php',
        'php3',
        'php4',
        'php5',
        'php6',
        'php7',
        'php8',
        'phtml',
        'pht',
        'phar',
        'phpt',
        'pgif',
        'shtml',
        'shtm',
        'stm',
        'pl',
        'cgi',
        'py',
        'asp',
        'aspx',
        'ashx',
        'jsp',
        'jspx',
        'cfm',
        'cfml',
        'htaccess',
        'htpasswd',
        'ini',
        'cer',
        'asa',
    ],

    /*
     * Only allow remote files to be imported from specific host(s)
     * If empty, will allow any host that is not a private IP address or localhost
     */
    'allowed_remote_hosts' => [],

    /*
     * Only allow remote files to be imported from URLs with specific scheme(s)
     * If empty, will allow any scheme supported by the application.
     * If modifying this value, be sure to also update the pattern matching in `source_adapters` as well
     */
    'allowed_remote_schemes' => ['https'],

    /*
     * Whether allowed_remote_hosts, allowed_remote_schemes, and private IP address
     * validation should be applied to each step of a redirect chain
     */
    'validate_remote_url_redirects' => true,

    /*
     * Maximum number of redirects permitted for remote URLs
     * Only applied if validate_remote_url_redirects is enabled
     */
    'max_remote_url_redirects' => 5,

    /*
     * Only allow files matching specific aggregate type(s) to be uploaded
     */
    'allowed_aggregate_types' => [],

    /*
     * List of aggregate types recognized by the application
     *
     * Each type should list the MIME types and extensions
     * that should be recognized for the type
     */
    'aggregate_types' => [
        Plank\Mediable\Media::TYPE_IMAGE => [
            'mime_types' => [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'image/x-icon',
                'image/vnd.microsoft.icon',
                'image/ico',
                'image/icon',
                'image/heic',
            ],
            'extensions' => [
                'jpg',
                'jpeg',
                'png',
                'gif',
                'webp',
                'ico',
                'heic',
            ],
        ],
        Plank\Mediable\Media::TYPE_IMAGE_VECTOR => [
            'mime_types' => [
                'image/svg+xml',
            ],
            'extensions' => [
                'svg',
            ],
        ],
        Plank\Mediable\Media::TYPE_PDF => [
            'mime_types' => [
                'application/pdf',
            ],
            'extensions' => [
                'pdf',
            ],
        ],
        Plank\Mediable\Media::TYPE_AUDIO => [
            'mime_types' => [
                'audio/aac',
                'audio/ogg',
                'audio/mpeg',
                'audio/mp3',
                'audio/mpeg',
                'audio/wav',
            ],
            'extensions' => [
                'aac',
                'ogg',
                'oga',
                'mp3',
                'wav',
            ],
        ],
        Plank\Mediable\Media::TYPE_VIDEO => [
            'mime_types' => [
                'video/mp4',
                'video/mpeg',
                'video/ogg',
                'video/webm',
            ],
            'extensions' => [
                'mp4',
                'm4v',
                'mov',
                'ogv',
                'webm',
            ],
        ],
        Plank\Mediable\Media::TYPE_ARCHIVE => [
            'mime_types' => [
                'application/zip',
                'application/x-compressed-zip',
                'multipart/x-zip',
            ],
            'extensions' => [
                'zip',
            ],
        ],
        Plank\Mediable\Media::TYPE_DOCUMENT => [
            'mime_types' => [
                'text/plain',
                'application/plain',
                'text/xml',
                'text/json',
                'application/json',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ],
            'extensions' => [
                'doc',
                'docx',
                'txt',
                'text',
                'xml',
                'json',
            ],
        ],
        Plank\Mediable\Media::TYPE_SPREADSHEET => [
            'mime_types' => [
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'extensions' => [
                'xls',
                'xlsx',
            ],
        ],
        Plank\Mediable\Media::TYPE_PRESENTATION => [
            'mime_types' => [
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
            ],
            'extensions' => [
                'ppt',
                'pptx',
                'ppsx',
            ],
        ],
    ],

    /*
     * List of adapters to use for various source inputs
     *
     * Adapters can map either to a class or a pattern (regex)
     */
    'source_adapters' => [
        'class' => [
            Symfony\Component\HttpFoundation\File\UploadedFile::class => Plank\Mediable\SourceAdapters\UploadedFileAdapter::class,
            Symfony\Component\HttpFoundation\File\File::class         => Plank\Mediable\SourceAdapters\FileAdapter::class,
            Psr\Http\Message\StreamInterface::class                   => Plank\Mediable\SourceAdapters\StreamAdapter::class,
        ],
        'pattern' => [
            '^https?://'       => Plank\Mediable\SourceAdapters\RemoteUrlAdapter::class,
            '^/'               => Plank\Mediable\SourceAdapters\LocalPathAdapter::class,
            '^[a-zA-Z]:\\\\'   => Plank\Mediable\SourceAdapters\LocalPathAdapter::class,
            '^data:/?/?[^,]*,' => Plank\Mediable\SourceAdapters\DataUrlAdapter::class,
        ],
    ],

    /*
     * List of URL Generators to use for handling various filesystem drivers
     *
     */
    'url_generators' => [
        'local' => Plank\Mediable\UrlGenerators\LocalUrlGenerator::class,
        's3'    => Plank\Mediable\UrlGenerators\S3UrlGenerator::class,
    ],

    /**
     * Should mediable instances automatically reload their media relationships after modification are made to a tag.
     *
     * If true, will automatically reload media the next time `getMedia()`, `getMediaMatchAll()` or `getAllMediaByTag()` are called.
     */
    'rehydrate_media' => true,

    /**
     * Detach associated media when mediable model is soft deleted.
     */
    'detach_on_soft_delete' => false,

    /**
     * Prevents loading migrations from the package.
     *
     * Use this if you are renaming the published migrations and want to prevent them from being loaded twice.
     */
    'ignore_migrations' => false,

    /**
     * List of file sanitizers to apply to uploaded files before they are stored
     * Used to apply security measures to prevent malicious files from being uploaded,
     * e.g. stripping executable javascript from SVGs
     */
    'file_sanitizers' => [
        Plank\Mediable\FileSanitizers\SvgSanitizer::class,
    ],

    /**
     * Configuration for image optimization
     */
    'image_optimization' => [
        /**
         * Whether to apply image optimization after performing image manipulations by default
         */
        'enabled' => true,
        /**
         * array of optimizers to use, which should implement \Spatie\ImageOptimizer\Optimizer
         * Each can be passed an array of command line arguments to be passed to the optimizer
         */
        'optimizers' => [
            Spatie\ImageOptimizer\Optimizers\Jpegoptim::class => [
                '--max=85',
                '--strip-all',
                '--all-progressive',
            ],
            Spatie\ImageOptimizer\Optimizers\Pngquant::class => [
                '--quality=85',
                '--force',
                '--skip-if-larger',
            ],
            Spatie\ImageOptimizer\Optimizers\Optipng::class => [
                '-i0',
                '-o2',
                '-quiet',
            ],
            Spatie\ImageOptimizer\Optimizers\Gifsicle::class => [
                '-b',
                '-O3',
            ],
            Spatie\ImageOptimizer\Optimizers\Cwebp::class => [
                '-q 80',
                '-m 6',
                '-pass 10',
                '-mt',
            ],
            Spatie\ImageOptimizer\Optimizers\Avifenc::class => [
                '-a cq-level=23',
                '-j all',
                '--min 0',
                '--max 63',
                '--minalpha 0',
                '--maxalpha 63',
                '-a end-usage=q',
                '-a tune=ssim',
            ],
        ],
    ],

    /**
     * Configuration for image variants
     */
    'image_variants' => [
        'thumb' => [
            'width'  => 100,
            'height' => 100,
        ],
    ],

    /**
     * Variant generation guardrails (see App\Actions\Media\DispatchImageVariantsAction).
     *
     * `image_variants_max_pixels` is the largest decoded image (width * height) the
     * queue worker may be asked to process. GD needs ~4 bytes per pixel, so size
     * it against the worker's PHP memory_limit (16 MP fits 256M).
     *
     * `image_variants_queue` is the queue consumed by Horizon's media supervisor.
     * In e2e set it to `e2e`, the only queue that environment consumes.
     */
    'image_variants_max_pixels' => (int) env('MEDIABLE_VARIANT_MAX_PIXELS', 16_000_000),
    'image_variants_queue'      => env('MEDIABLE_VARIANTS_QUEUE', 'media'),
];
