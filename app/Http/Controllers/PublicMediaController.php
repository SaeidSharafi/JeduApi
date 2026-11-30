<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves public media from the configured public disk at the stable
 * `/storage/...` path.
 *
 * The storefront addresses every CMS image through this path, so it never has
 * to trust an object-storage host in `next.config.mjs` (a standalone build
 * freezes that config). With a local disk the web server answers first from the
 * `public/storage` symlink; this route is what answers when the public disk is
 * an S3 bucket, whose objects have no on-disk file.
 */
final class PublicMediaController extends Controller
{
    public function __invoke(string $path): StreamedResponse|Response
    {
        $path = mb_ltrim($path, '/');

        // Reject traversal and control bytes before touching storage.
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')
                         || in_array('..', explode('/', $path), true)) {
            abort(404);
        }

        $diskName = (string) config('mediable.default_disk');
        $disk     = Storage::disk($diskName);
        $root     = mb_trim((string) config("filesystems.disks.{$diskName}.root"), '/');

        // Flysystem's url() prepends the disk root, so a generated URL looks
        // like /storage/public/<key>. The disk adds that root itself when it
        // resolves the path, so strip it here; paths without it still work.
        if ($root !== '' && $path !== $root && str_starts_with($path, $root.'/')) {
            $path = mb_substr($path, mb_strlen($root) + 1);
        }

        if (! $disk->exists($path)) {
            abort(404);
        }

        return $disk->response($path, null, [
            'Cache-Control'          => 'public, max-age=86400, stale-while-revalidate=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
