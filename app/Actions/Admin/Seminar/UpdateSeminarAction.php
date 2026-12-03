<?php

declare(strict_types=1);

namespace App\Actions\Admin\Seminar;

use App\Actions\Admin\GetThumbnailUrlAction;
use App\Contracts\Cache\CacheStore;
use App\Data\Admin\Seminar\CreateSeminarData;
use App\Enums\System\CacheTag;
use App\Enums\System\StorefrontTag;
use App\Events\StorefrontCacheInvalidated;
use App\Helpers\OutcomesNormalizer;
use App\Models\Seminar;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

final class UpdateSeminarAction
{
    public function __construct(
        private GetThumbnailUrlAction $thumbnailUrlAction,
        private CacheStore $cache,
    ) {}

    public function handle(CreateSeminarData $data, Seminar $seminar): void
    {
        DB::transaction(function () use ($data, $seminar): void {
            $valdiatedData = $data->except('media', 'categories', 'digital_assets')->toArray();
            if (! $data->outcomes instanceof Optional) {
                $valdiatedData['outcomes'] = OutcomesNormalizer::normalize($data->outcomes);
            }
            $valdiatedData['thumbnail_url'] = $this->thumbnailUrlAction->handle($data->media);
            $seminar->update($valdiatedData);
            $seminar->products()->update(['slug' => $data->slug]);
            $mediaToAttach       = $data->media;
            $categoriesToAttach  = $data->categories;
            $digitalAssetsAttach = $data->digital_assets;
            $seminar->categories()->sync($categoriesToAttach);
            $seminar->digitalAssets()->sync($digitalAssetsAttach);
            foreach (['gallery', 'video', 'cover'] as $tag) {
                $mediaIds = $mediaToAttach[$tag] ?? null;
                if (is_array($mediaIds)) {
                    $seminar->syncMedia($mediaIds, $tag);
                }
            }
        });

        $this->cache->invalidate(CacheTag::Catalog);
        StorefrontCacheInvalidated::dispatch(...StorefrontTag::catalogWith(StorefrontTag::CatalogCategories, StorefrontTag::HomeBlocks));
    }
}
