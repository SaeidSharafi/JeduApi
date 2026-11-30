<?php

declare(strict_types=1);

namespace App\Data\Admin\DigitalAsset;

use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\Data;

final class DownloadFileData extends Data
{
    public function __construct(
        public string $path,
        public string $name,
        public int $size,
        public ?string $size_label,
        public ?Verta $modified_at,
    ) {}

    /**
     * @param  array{path: string, name: string, size: int, modified_at: int, extension: string}  $entry
     */
    public static function fromEntry(array $entry): self
    {
        return new self(
            path: $entry['path'],
            name: $entry['name'],
            size: $entry['size'],
            size_label: formatFileSize($entry['size']),
            modified_at: $entry['modified_at'] > 0
                ? Verta::instance(Carbon::createFromTimestamp($entry['modified_at']))
                : null,
        );
    }
}
