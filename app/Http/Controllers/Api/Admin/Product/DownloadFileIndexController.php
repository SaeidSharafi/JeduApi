<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Product;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\DigitalAsset\DownloadFileData;
use App\Data\Admin\DigitalAsset\DownloadFolderData;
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
final class DownloadFileIndexController extends Controller
{
    /**
     * List staged download files.
     *
     * Browses one folder of the configured private download library, newest
     * files first. Without a search term the response lists that folder's
     * subfolders; with one it searches recursively inside the folder. Internal
     * folders, dotfiles and script extensions are omitted. No storage URLs or
     * credentials are returned; select a path to obtain a media ID.
     *
     * @queryParam folder string Folder to list, relative to the library root. Omit for the root.
     * @queryParam search string Search filenames recursively from the current folder.
     * @queryParam cursor string Opaque cursor taken from `metadata.next_cursor`.
     * @queryParam per_page integer Page size between 1 and 100. Default is 20.
     *
     * @responseFile 200 resources/responses/admin/digital-asset/download-files.json
     */
    public function __invoke(DownloadFileLibrary $library): ApiResponseInterface
    {
        Gate::authorize('view-any', DigitalAsset::class);

        $maximum = (int) config('digital_asset.download_library.max_per_page', 100);

        $validated = request()->validate([
            'folder'   => ['nullable', 'string', 'max:512'],
            'search'   => ['nullable', 'string', 'max:120'],
            'cursor'   => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.$maximum],
        ]);

        $result = $library->browse(
            folder: $validated['folder'] ?? null,
            search: $validated['search'] ?? null,
            cursor: $validated['cursor'] ?? null,
            perPage: isset($validated['per_page']) ? (int) $validated['per_page'] : null,
        );

        return apiResponse()->success(
            array_map(DownloadFileData::fromEntry(...), $result['files']),
            metadata: [
                'folder'      => $result['folder'],
                'breadcrumbs' => $result['breadcrumbs'],
                'folders'     => array_map(DownloadFolderData::fromEntry(...), $result['folders']),
                'next_cursor' => $result['next_cursor'],
                'total'       => $result['total'],
                'truncated'   => $result['truncated'],
            ],
        );
    }
}
