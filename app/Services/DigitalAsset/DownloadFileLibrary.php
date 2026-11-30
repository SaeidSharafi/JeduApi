<?php

declare(strict_types=1);

namespace App\Services\DigitalAsset;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Plank\Mediable\Facades\MediaUploader;
use Plank\Mediable\Media;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Browses the private download library and registers a chosen file as a Media
 * record, so an admin can attach an already-uploaded file without sending its
 * bytes through the API.
 *
 * @phpstan-type Entry array{path: string, name: string, size: int, modified_at: int, extension: string}
 */
final class DownloadFileLibrary
{
    /**
     * Browse one folder level, newest files first.
     *
     * A search term switches to a recursive lookup inside the current folder so
     * an operator can jump straight to a known file; folders are only returned
     * when not searching.
     *
     * @return array{files: list<Entry>, folders: list<array{name: string, path: string}>, breadcrumbs: list<array{name: string, path: string}>, folder: string, next_cursor: ?string, total: int, truncated: bool}
     */
    public function browse(?string $folder = null, ?string $search = null, ?string $cursor = null, ?int $perPage = null): array
    {
        $disk      = $this->disk();
        $root      = $this->root();
        $folder    = $this->normalizeFolder($folder);
        $full      = $this->absoluteFolder($folder);
        $perPage   = $this->pageSize($perPage);
        $blocked   = $this->blockedExtensions();
        $needle    = filled($search) ? mb_strtolower(mb_trim((string) $search)) : null;
        $entries   = [];
        $folders   = [];
        $truncated = false;

        if ($full !== '' && ! $disk->directoryExists($full)) {
            throw ValidationException::withMessages([
                'folder' => __('messages.digital_asset.library_folder_missing'),
            ]);
        }

        foreach ($disk->listContents($full, $needle !== null) as $item) {
            $path = $this->relativePath($item->path(), $root);

            if ($path === null || $path === $folder) {
                continue;
            }

            $relative = $folder === '' ? $path : mb_substr($path, mb_strlen($folder) + 1);

            if ($item->isDir()) {
                if ($needle === null && $this->isListablePath($relative)) {
                    $folders[] = ['name' => basename($relative), 'path' => $path];
                }

                continue;
            }

            if (! $this->isListablePath($relative)) {
                continue;
            }

            if (count($entries) >= $this->maxFiles()) {
                $truncated = true;

                break;
            }

            $extension = $this->extensionOf($path);

            if ($extension === null || in_array($extension, $blocked, true)) {
                continue;
            }

            if ($needle !== null && mb_strpos(mb_strtolower($path), $needle) === false) {
                continue;
            }

            $entries[] = [
                'path'        => $path,
                'name'        => basename($path),
                'size'        => max(0, (int) ($item->fileSize() ?? 0)),
                'modified_at' => (int) ($item->lastModified() ?? 0),
                'extension'   => $extension,
            ];
        }

        usort($folders, static fn (array $left, array $right): int => strcmp(mb_strtolower($left['path']), mb_strtolower($right['path'])));
        usort($entries, static fn (array $left, array $right): int => [$right['modified_at'], $left['path']] <=> [$left['modified_at'], $right['path']]);

        $entries = $this->afterCursor($entries, $cursor);
        $total   = count($entries);
        $page    = array_slice($entries, 0, $perPage);
        $hasMore = count($entries) > $perPage;
        $last    = end($page);

        return [
            'files'       => $page,
            'folders'     => $folders,
            'breadcrumbs' => $this->breadcrumbs($folder),
            'folder'      => $folder,
            'next_cursor' => $hasMore && $last !== false ? $this->encodeCursor($last) : null,
            'total'       => $total,
            'truncated'   => $truncated,
        ];
    }

    /**
     * Resolve a library path to a Media record, creating the record once.
     *
     * @return array{media: Media, created: bool, path: string}
     */
    public function register(string $path): array
    {
        $disk     = $this->disk();
        $fullPath = $this->normalize($path);
        $this->assertSelectable($disk, $fullPath);

        [$directory, $filename, $extension] = $this->split($fullPath);

        $existing = Media::query()
            ->where('disk', $this->diskName())
            ->where('directory', $directory)
            ->where('filename', $filename)
            ->where('extension', $extension)
            ->first();

        if ($existing instanceof Media) {
            return ['media' => $existing, 'created' => false, 'path' => $fullPath];
        }

        $media = Media::query()->forceCreate([
            'disk'           => $this->diskName(),
            'directory'      => $directory,
            'filename'       => $filename,
            'extension'      => $extension,
            'mime_type'      => $this->mimeFor($extension, $disk->mimeType($fullPath)),
            'aggregate_type' => $this->aggregateFor($extension, $disk->mimeType($fullPath)),
            'size'           => (int) $disk->size($fullPath),
            'alt'            => '',
        ]);

        return ['media' => $media, 'created' => true, 'path' => $fullPath];
    }

    public function diskName(): string
    {
        return (string) config('digital_asset.download_library.disk');
    }

    public function root(): string
    {
        return mb_trim((string) config('digital_asset.download_library.path', ''), '/');
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private function breadcrumbs(string $folder): array
    {
        if ($folder === '') {
            return [];
        }

        $crumbs = [];
        $path   = '';

        foreach (explode('/', $folder) as $segment) {
            $path     = $path === '' ? $segment : $path.'/'.$segment;
            $crumbs[] = ['name' => $segment, 'path' => $path];
        }

        return $crumbs;
    }

    private function normalizeFolder(?string $folder): string
    {
        $folder = mb_trim((string) $folder, "/ \t\n\r\0\x0B");

        if ($folder === '') {
            return '';
        }

        if (str_contains($folder, '\\') || str_contains($folder, "\0") || str_starts_with($folder, '/')) {
            $this->rejectPath();
        }

        foreach (explode('/', $folder) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                $this->rejectPath();
            }

            if (in_array($segment, $this->ignoredNames(), true)) {
                $this->rejectPath();
            }
        }

        return $folder;
    }

    private function absoluteFolder(string $folder): string
    {
        $root = $this->root();

        if ($folder === '') {
            return $root;
        }

        return $root === '' ? $folder : $root.'/'.$folder;
    }

    private function disk(): FilesystemAdapter
    {
        $name = $this->diskName();

        if ($name === '' || ! in_array($name, (array) config('mediable.allowed_disks', []), true)) {
            throw ValidationException::withMessages([
                'disk' => __('messages.digital_asset.library_disk_unknown'),
            ]);
        }

        if (config("filesystems.disks.{$name}.visibility") !== 'private') {
            throw ValidationException::withMessages([
                'disk' => __('messages.digital_asset.library_disk_not_private'),
            ]);
        }

        return Storage::disk($name);
    }

    /**
     * @return list<string>
     */
    private function ignoredNames(): array
    {
        return array_values(array_filter(
            array_map('strval', (array) config('digital_asset.download_library.ignore', [])),
            static fn (string $entry): bool => $entry !== ''
        ));
    }

    /**
     * @return list<string>
     */
    private function blockedExtensions(): array
    {
        return array_map('mb_strtolower', array_map('strval', (array) config('digital_asset.download_library.blocked_extensions', [])));
    }

    private function pageSize(?int $perPage): int
    {
        $maximum = max(1, (int) config('digital_asset.download_library.max_per_page', 100));
        $default = (int) config('digital_asset.download_library.per_page', 20);

        return max(1, min($perPage ?? $default, $maximum));
    }

    private function maxFiles(): int
    {
        return max(1, (int) config('digital_asset.download_library.max_files', 20_000));
    }

    private function maxSize(): int
    {
        return max(1, (int) config('digital_asset.download_library.max_size_bytes', 2_000_000_000));
    }

    private function relativePath(string $path, string $root): ?string
    {
        $path = mb_trim($path, '/');

        if ($root === '') {
            return $path;
        }

        if (! str_starts_with($path, $root.'/')) {
            return null;
        }

        return mb_substr($path, mb_strlen($root) + 1);
    }

    private function isListablePath(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.') || in_array($segment, $this->ignoredNames(), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Normalize a client-supplied path into a disk path inside the configured root.
     */
    private function normalize(string $path): string
    {
        $path = mb_trim($path);

        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            $this->rejectPath();
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                $this->rejectPath();
            }

            if (in_array($segment, $this->ignoredNames(), true)) {
                $this->rejectPath();
            }
        }

        $root = $this->root();

        return $root === '' ? implode('/', $segments) : $root.'/'.implode('/', $segments);
    }

    private function rejectPath(): never
    {
        throw ValidationException::withMessages([
            'path' => __('messages.digital_asset.library_path_invalid'),
        ]);
    }

    private function assertSelectable(FilesystemAdapter $disk, string $path): void
    {
        if (! $disk->fileExists($path)) {
            throw ValidationException::withMessages([
                'path' => __('messages.digital_asset.library_file_missing'),
            ]);
        }

        $extension = $this->extensionOf($path);

        if ($extension === null || in_array($extension, $this->blockedExtensions(), true)) {
            $this->rejectPath();
        }

        if ((int) $disk->size($path) > $this->maxSize()) {
            throw ValidationException::withMessages([
                'path' => __('messages.digital_asset.library_file_too_large'),
            ]);
        }
    }

    private function extensionOf(string $path): ?string
    {
        $name     = basename($path);
        $position = mb_strrpos($name, '.');

        if ($position === false || $position === 0 || $position === mb_strlen($name) - 1) {
            return null;
        }

        $extension = mb_strtolower(mb_substr($name, $position + 1));

        return preg_match('/^[a-z0-9]{1,16}$/', $extension) === 1 ? $extension : null;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function split(string $path): array
    {
        $extension = (string) $this->extensionOf($path);
        $name      = basename($path);
        $filename  = mb_substr($name, 0, (int) mb_strrpos($name, '.'));
        $directory = dirname($path);

        return [$directory === '.' ? '' : $directory, $filename, $extension];
    }

    private function mimeFor(string $extension, ?string $detected): string
    {
        $byExtension = MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null;

        if (filled($byExtension)) {
            return $byExtension;
        }

        return filled($detected) ? $detected : 'application/octet-stream';
    }

    private function aggregateFor(string $extension, ?string $detected): string
    {
        try {
            return MediaUploader::inferAggregateType($this->mimeFor($extension, $detected), $extension);
        } catch (Throwable) {
            return Media::TYPE_OTHER;
        }
    }

    /**
     * @param  list<Entry>  $entries
     * @return list<Entry>
     */
    private function afterCursor(array $entries, ?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return $entries;
        }

        [$modifiedAt, $path] = $this->decodeCursor($cursor);

        return array_values(array_filter(
            $entries,
            static fn (array $entry): bool => $entry['modified_at'] < $modifiedAt
                || ($entry['modified_at'] === $modifiedAt && strcmp($entry['path'], $path) > 0)
        ));
    }

    private function encodeCursor(array $entry): string
    {
        return mb_rtrim(strtr(base64_encode($entry['modified_at'].'|'.$entry['path']), '+/', '-_'), '=');
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function decodeCursor(string $cursor): array
    {
        $padded  = mb_str_pad(strtr($cursor, '-_', '+/'), (int) ceil(mb_strlen($cursor) / 4) * 4, '=');
        $decoded = base64_decode($padded, true);

        if ($decoded === false || preg_match('/^(\d+)\|(.+)$/s', $decoded, $matches) !== 1) {
            throw ValidationException::withMessages([
                'cursor' => __('messages.digital_asset.library_cursor_invalid'),
            ]);
        }

        return [(int) $matches[1], $matches[2]];
    }
}
