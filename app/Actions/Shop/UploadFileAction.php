<?php

declare(strict_types=1);

namespace App\Actions\Shop;

use Illuminate\Http\UploadedFile;
use Plank\Mediable\Facades\MediaUploader;
use Plank\Mediable\Media;

final class UploadFileAction
{
    public function handle(UploadedFile $file, bool $isPublic = true): Media
    {
        $uploader = MediaUploader::fromSource($file);
        if (! $isPublic) {
            $uploader->makePrivate();
        }

        return $uploader
            ->toDisk($isPublic ? config('mediable.default_disk', 'public') : config('mediable.private_disk', 'local'))
            ->toDirectory('forms/attachments')
            ->onDuplicateIncrement()
            ->upload();
    }
}
