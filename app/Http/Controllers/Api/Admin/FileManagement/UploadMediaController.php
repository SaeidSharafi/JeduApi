<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\FileManagement;

use App\Actions\Media\DispatchImageVariantsAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\MediaData;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Plank\Mediable\Facades\MediaUploader;

final class UploadMediaController extends Controller
{
    /**
     * Upload a media file and return its info.
     *
     *
     *
     * @authenticated
     *
     * @group Admin - Media Management
     *
     * @bodyParam file file required The media file to upload
     * @bodyParam alt string optional The alt text for the media file
     *
     * @responseFile 201 resources/responses/admin/media/upload.json
     */
    public function __invoke(Request $request, DispatchImageVariantsAction $dispatchImageVariants): ApiResponseInterface
    {
        // Laravel's `max` rule expects kilobytes; the config stores bytes.
        $maxFileSize = (int) ceil((int) config('mediable.max_size') / 1024);

        $request->validate([
            'file' => 'required|file|max:'.$maxFileSize,
            'alt'  => 'nullable|string|max:255',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $alt  = (string) $request->string('alt');

        $media = MediaUploader::fromSource($file)
            ->toDisk(config('mediable.default_disk', 'public'))
            ->withAltAttribute($alt)
            ->onDuplicateIncrement()
            ->upload();

        $dispatchImageVariants->handle($media, 'thumb');

        return apiResponse()->created(MediaData::fromModel($media), message: __('messages.success'));
    }
}
