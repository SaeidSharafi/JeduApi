<?php

declare(strict_types=1);

namespace App\Data\Admin\DigitalAsset;

use Plank\Mediable\Media;
use Spatie\LaravelData\Data;

final class DownloadFileSelectionData extends Data
{
    public function __construct(
        public int $id,
        public string $path,
        public string $name,
        public int $size,
        public string $mime_type,
        public string $extension,
        public bool $created,
    ) {}

    public static function fromMedia(Media $media, string $path, bool $created): self
    {
        return new self(
            id: (int) $media->getKey(),
            path: $path,
            name: $media->basename,
            size: (int) $media->size,
            mime_type: $media->mime_type,
            extension: $media->extension,
            created: $created,
        );
    }
}
