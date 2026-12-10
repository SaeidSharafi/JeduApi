<?php

declare(strict_types=1);

namespace App\Actions\Media;

use Illuminate\Support\Facades\Log;
use Plank\Mediable\Jobs\CreateImageVariants;
use Plank\Mediable\Media;
use Throwable;

/**
 * Queues variant generation for the media that can actually be decoded.
 *
 * Two guardrails run before dispatch:
 *
 * 1. Format: the image aggregate type covers more formats than the `thumb`
 *    variant can handle (`ico`, `heic` without HEIF support). The check uses
 *    the MIME type sniffed from the file contents, not the client extension.
 *
 * 2. Size: GD decodes into an uncompressed bitmap (~4 bytes per pixel), so a
 *    large but small-on-disk image exhausts the queue worker's memory_limit
 *    with an uncatchable fatal error. Dimensions are read from the file header
 *    (no decoding) and images above `mediable.image_variants_max_pixels` are
 *    skipped. That value must be sized for the QUEUE WORKER's memory_limit,
 *    not the web process that runs this action.
 *
 * Accepted jobs go to the dedicated media queue so heavy decodes are capped at
 * a few concurrent processes and cannot compete with ordinary jobs.
 */
final class DispatchImageVariantsAction
{
    /**
     * Content-sniffed MIME types the variant pipeline can decode and re-encode.
     *
     * @var list<string>
     */
    private const DECODABLE_IMAGE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Fallback when the config key is missing (~16 MP, sized for a 256M worker).
     */
    private const DEFAULT_MAX_PIXELS = 16_000_000;

    /**
     * Bytes read from the start of the file to find the dimensions.
     */
    private const HEADER_BYTES = 1_048_576;

    public function handle(Media $media, string $variantName): void
    {
        if (! $this->isDecodableImage($media)) {
            return;
        }

        if (! $this->isWithinPixelBudget($media)) {
            Log::warning('Skipping image variants: image exceeds pixel budget or dimensions unreadable.', [
                'media_id' => $media->getKey(),
                'variant' => $variantName,
                'size_bytes' => $media->size,
            ]);

            return;
        }

        CreateImageVariants::dispatch($media, $variantName)
            ->onQueue((string) config('mediable.image_variants_queue', 'media'));
    }

    private function isDecodableImage(Media $media): bool
    {
        return in_array(
            mb_strtolower((string) $media->mime_type),
            self::DECODABLE_IMAGE_MIME_TYPES,
            true
        );
    }

    private function isWithinPixelBudget(Media $media): bool
    {
        try {
            $header = $media->stream()->read(self::HEADER_BYTES);
            $info = @getimagesizefromstring($header);
        } catch (Throwable) {
            return false;
        }

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return false;
        }

        $maxPixels = (int) config('mediable.image_variants_max_pixels', self::DEFAULT_MAX_PIXELS);

        return $info[0] * $info[1] <= $maxPixels;
    }
}
