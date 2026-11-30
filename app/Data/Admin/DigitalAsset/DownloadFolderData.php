<?php

declare(strict_types=1);

namespace App\Data\Admin\DigitalAsset;

use Spatie\LaravelData\Data;

final class DownloadFolderData extends Data
{
    public function __construct(
        public string $name,
        public string $path,
    ) {}

    /**
     * @param  array{name: string, path: string}  $entry
     */
    public static function fromEntry(array $entry): self
    {
        return new self(name: $entry['name'], path: $entry['path']);
    }
}
