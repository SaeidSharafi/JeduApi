<?php

declare(strict_types=1);

namespace App\Actions\Admin\DigitalAsset;

use App\Actions\Admin\GetThumbnailUrlAction;
use App\Contracts\Cache\CacheStore;
use App\Data\Admin\DigitalAsset\CreateDigitalAssetData;
use App\Enums\System\CacheTag;
use App\Enums\System\StorefrontTag;
use App\Events\StorefrontCacheInvalidated;
use App\Helpers\OutcomesNormalizer;
use App\Models\DigitalAsset;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

final readonly class UpdateDigitalAssetAction
{
    public function __construct(
        private GetThumbnailUrlAction $thumbnailUrlAction,
        private CacheStore $cache,
    ) {}

    /**
     * Execute the action.
     */
    public function handle(CreateDigitalAssetData $data, DigitalAsset $digitalAsset): void
    {
        DB::transaction(function () use ($digitalAsset, $data): void {
            $mediaToAttach      = $data->media;
            $attachments        = $data->attachments;
            $categoriesToAttach = $data->categories;
            $valdiatedData      = $data->except('media', 'attachments', 'categories')->toArray();
            if (! $data->outcomes instanceof Optional) {
                $valdiatedData['outcomes'] = OutcomesNormalizer::normalize($data->outcomes);
            }
            $valdiatedData['thumbnail_url'] = $this->thumbnailUrlAction->handle($data->media);

            $digitalAsset->update($valdiatedData);

            $digitalAsset->products()->update(['slug' => $data->slug]);
            $digitalAsset->categories()->sync($categoriesToAttach);

            $digitalAsset->syncMedia(data_get($attachments, 'preview'), 'preview');
            $digitalAsset->syncMedia(data_get($attachments, 'main'), 'main');
            foreach (['gallery', 'video', 'cover'] as $tag) {
                $mediaIds = $mediaToAttach[$tag] ?? null;
                if (is_array($mediaIds)) {
                    $digitalAsset->syncMedia($mediaIds, $tag);
                }
            }
        });

        $this->cache->invalidate(CacheTag::Search, CacheTag::Catalog);
        StorefrontCacheInvalidated::dispatch(...StorefrontTag::catalogWith(StorefrontTag::CatalogCategories, StorefrontTag::HomeBlocks));
    }
}
