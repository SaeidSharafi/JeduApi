<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Services\DigitalAsset\DownloadFileLibrary;
use Illuminate\Support\Facades\Storage;
use Plank\Mediable\Media;

mutates(DownloadFileLibrary::class);

uses(Tests\Support\Traits\AuthTestTrait::class);

beforeEach(function (): void {
    Storage::fake('local');
    config([
        'digital_asset.download_library.disk'           => 'local',
        'digital_asset.download_library.path'           => '',
        'digital_asset.download_library.ignore'         => ['imports'],
        'digital_asset.download_library.max_size_bytes' => 2_000_000_000,
    ]);
});

function putDownload(string $path, string $contents = 'payload', ?int $modifiedAt = null): void
{
    Storage::disk('local')->put($path, $contents);

    if ($modifiedAt !== null) {
        touch(Storage::disk('local')->path($path), $modifiedAt);
    }
}

describe('listing staged downloads', function (): void {
    it('requires an authenticated staff member', function (): void {
        $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))
            ->assertUnauthorized();
    });

    it('rejects staff without digital asset permission', function (): void {
        $this->unauthorized_user();

        $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))
            ->assertForbidden();
    });

    it('browses the root folder with files and subfolders', function (): void {
        putDownload('jamohtava/products/3166/download-1.jpg', 'jpeg-bytes');
        putDownload('top-level.zip', 'zip-bytes');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $response = $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))
            ->assertOk();

        expect(collect($response->json('data'))->pluck('path')->all())->toBe(['top-level.zip'])
            ->and(collect($response->json('metadata.folders'))->pluck('path')->all())->toBe(['jamohtava'])
            ->and($response->json('metadata.folder'))->toBe('')
            ->and($response->json('metadata.breadcrumbs'))->toBe([]);

        $file = collect($response->json('data'))->firstWhere('path', 'top-level.zip');
        expect($file['name'])->toBe('top-level.zip')
            ->and($file['size'])->toBe(9)
            ->and($file['size_label'])->not->toBeEmpty()
            ->and($file['modified_at'])->not->toBeEmpty();
    });

    it('lists one folder level with breadcrumbs', function (): void {
        putDownload('jamohtava/products/3166/download-1.jpg', 'jpeg-bytes');
        putDownload('jamohtava/products/3166/gallery-1.jpg', 'jpeg-bytes');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $products = $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['folder' => 'jamohtava/products']))
            ->assertOk();

        expect($products->json('metadata.folders'))->toBe([['name' => '3166', 'path' => 'jamohtava/products/3166']])
            ->and($products->json('data'))->toBe([])
            ->and(collect($products->json('metadata.breadcrumbs'))->pluck('path')->all())
            ->toBe(['jamohtava', 'jamohtava/products']);

        $files = $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['folder' => 'jamohtava/products/3166']))
            ->assertOk();

        expect(collect($files->json('data'))->pluck('name')->sort()->values()->all())
            ->toBe(['download-1.jpg', 'gallery-1.jpg'])
            ->and($files->json('metadata.folders'))->toBe([]);
    });

    it('rejects an unknown or unsafe folder', function (string $folder): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['folder' => $folder]))
            ->assertUnprocessable();
    })->with([
        'missing'    => 'does/not/exist',
        'traversal'  => '../etc',
        'dot'        => 'jamohtava/./products',
        'backslash'  => 'jamohtava\\products',
        'ignored'    => 'imports',
    ]);

    it('ignores internal directories, dotfiles and dot-directories', function (): void {
        putDownload('imports/sheet.csv');
        putDownload('.hidden.zip');
        putDownload('.cache/nested.zip');
        putDownload('keep/report.zip');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $root = $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))->assertOk();

        expect(collect($root->json('metadata.folders'))->pluck('path')->all())->toBe(['keep'])
            ->and($root->json('data'))->toBe([]);

        $keep = $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['folder' => 'keep']))->assertOk();

        expect(collect($keep->json('data'))->pluck('path')->all())->toBe(['keep/report.zip']);
    });

    it('filters by a search term', function (): void {
        putDownload('alpha/design.zip');
        putDownload('beta/mockup.zip');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $paths = collect(
            $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['search' => 'mockup']))
                ->assertOk()
                ->json('data')
        )->pluck('path')->all();

        expect($paths)->toBe(['beta/mockup.zip']);
    });

    it('paginates with an opaque cursor', function (): void {
        putDownload('old.zip', modifiedAt: time() - 300);
        putDownload('middle.zip', modifiedAt: time() - 200);
        putDownload('newest.zip', modifiedAt: time() - 100);
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $first = $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['per_page' => 2]))
            ->assertOk();

        expect(collect($first->json('data'))->pluck('path')->all())
            ->toBe(['newest.zip', 'middle.zip']);

        $cursor = $first->json('metadata.next_cursor');
        expect($cursor)->toBeString()->not->toBeEmpty();

        $second = $this->getJson(route('api.v1.admin.digital-assets.download-files.index', [
            'per_page' => 2,
            'cursor'   => $cursor,
        ]))->assertOk();

        expect(collect($second->json('data'))->pluck('path')->all())->toBe(['old.zip'])
            ->and($second->json('metadata.next_cursor'))->toBeNull();
    });

    it('rejects an invalid cursor', function (): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['cursor' => 'not-a-cursor']))
            ->assertUnprocessable();
    });

    it('rejects a page size above the configured maximum', function (): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->getJson(route('api.v1.admin.digital-assets.download-files.index', ['per_page' => 101]))
            ->assertUnprocessable();
    });

    it('refuses to browse a public disk', function (): void {
        config(['digital_asset.download_library.disk' => 'public']);
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))
            ->assertUnprocessable();
    });
});

describe('selecting a staged download', function (): void {
    it('requires an authenticated staff member', function (): void {
        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'a.zip'])
            ->assertUnauthorized();
    });

    it('rejects staff without digital asset permission', function (): void {
        $this->unauthorized_user();

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'a.zip'])
            ->assertForbidden();
    });

    it('registers a media record for an existing private file', function (): void {
        putDownload('downloads/product.zip', 'zip-bytes');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $response = $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), [
            'path' => 'downloads/product.zip',
        ])->assertOk();

        $media = Media::query()->findOrFail($response->json('data.id'));

        expect($media->disk)->toBe('local')
            ->and($media->directory)->toBe('downloads')
            ->and($media->filename)->toBe('product')
            ->and($media->extension)->toBe('zip')
            ->and($media->mime_type)->toBe('application/zip')
            ->and($media->size)->toBe(9)
            ->and($media->aggregate_type)->not->toBeEmpty()
            ->and($response->json('data.created'))->toBeTrue()
            ->and($response->json('data.path'))->toBe('downloads/product.zip');
    });

    it('reuses the media record when the same file is selected twice', function (): void {
        putDownload('downloads/product.zip');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $first  = $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'downloads/product.zip']);
        $second = $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'downloads/product.zip']);

        expect($second->json('data.id'))->toBe($first->json('data.id'))
            ->and($second->json('data.created'))->toBeFalse()
            ->and(Media::query()->count())->toBe(1);
    });

    it('registers on the configured s3-backed private disk', function (): void {
        config(['digital_asset.download_library.disk' => 's3-private']);
        Storage::fake('s3-private');
        Storage::disk('s3-private')->put('downloads/book.pdf', 'pdf-bytes');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $response = $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), [
            'path' => 'downloads/book.pdf',
        ])->assertOk();

        expect(Media::query()->findOrFail($response->json('data.id'))->disk)->toBe('s3-private');
    });

    it('rejects unsafe or out-of-root paths', function (string $path): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => $path])
            ->assertUnprocessable();
    })->with([
        'parent traversal'  => '../secret.zip',
        'nested traversal'  => 'downloads/../../secret.zip',
        'current directory' => 'downloads/./product.zip',
        'absolute path'     => '/etc/passwd',
        'backslash'         => 'downloads\\product.zip',
        'empty'             => '',
        'empty segment'     => 'downloads//product.zip',
    ]);

    it('keeps the configured root out of returned and accepted paths', function (): void {
        config(['digital_asset.download_library.path' => 'jamohtava']);
        Storage::disk('local')->put('imports/other.zip', 'x');
        Storage::disk('local')->put('jamohtava/allowed.zip', 'x');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $paths = collect(
            $this->getJson(route('api.v1.admin.digital-assets.download-files.index'))->json('data')
        )->pluck('path')->all();
        expect($paths)->toBe(['allowed.zip']);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'imports/other.zip'])
            ->assertUnprocessable();

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'allowed.zip'])
            ->assertOk();
    });

    it('rejects files in an ignored directory', function (): void {
        Storage::disk('local')->put('imports/sheet.zip', 'x');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'imports/sheet.zip'])
            ->assertUnprocessable();
    });

    it('rejects a missing file', function (): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'missing.zip'])
            ->assertUnprocessable();
    });

    it('rejects executable and script extensions', function (): void {
        Storage::disk('local')->put('downloads/shell.php', '<?php echo 1;');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'downloads/shell.php'])
            ->assertUnprocessable();
    });

    it('rejects a file without an extension', function (): void {
        Storage::disk('local')->put('downloads/README', 'x');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'downloads/README'])
            ->assertUnprocessable();
    });

    it('rejects a file above the configured size limit', function (): void {
        config(['digital_asset.download_library.max_size_bytes' => 4]);
        Storage::disk('local')->put('downloads/large.zip', 'more-than-four-bytes');
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), ['path' => 'downloads/large.zip'])
            ->assertUnprocessable();
    });

    it('requires a path', function (): void {
        $this->authorized_user([PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.digital-assets.download-files.select'), [])
            ->assertUnprocessable();
    });
});
