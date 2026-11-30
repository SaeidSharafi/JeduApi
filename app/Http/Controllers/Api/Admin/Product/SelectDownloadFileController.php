<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Product;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\DigitalAsset\DownloadFileSelectionData;
use App\Data\Admin\DigitalAsset\SelectDownloadFileData;
use App\Http\Controllers\Controller;
use App\Models\DigitalAsset;
use App\Services\DigitalAsset\DownloadFileLibrary;
use Illuminate\Support\Facades\Gate;

/**
 * @group Admin - Digital Asset Management
 *
 * APIs for managing digital assets
 *
 * @authenticated Admin
 */
final class SelectDownloadFileController extends Controller
{
    /**
     * Select a staged download file.
     *
     * Registers the chosen private file as a Media record (reusing an existing
     * record for the same disk, folder and filename) and returns its ID for the
     * `attachments.main` field. File bytes never pass through the API.
     *
     * @responseFile 200 resources/responses/admin/digital-asset/download-file-select.json
     */
    public function __invoke(SelectDownloadFileData $data, DownloadFileLibrary $library): ApiResponseInterface
    {
        Gate::authorize('view-any', DigitalAsset::class);

        $result = $library->register($data->path);

        return apiResponse()->success(
            DownloadFileSelectionData::fromMedia($result['media'], $result['path'], $result['created']),
            message: $result['created']
                ? __('messages.digital_asset.library_file_registered')
                : __('messages.digital_asset.library_file_reused'),
        );
    }
}
