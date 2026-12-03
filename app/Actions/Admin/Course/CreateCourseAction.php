<?php

declare(strict_types=1);

namespace App\Actions\Admin\Course;

use App\Actions\Admin\GetThumbnailUrlAction;
use App\Contracts\Cache\CacheStore;
use App\Data\Admin\Course\CreateCourseData;
use App\Enums\System\CacheTag;
use App\Enums\System\StorefrontTag;
use App\Events\StorefrontCacheInvalidated;
use App\Helpers\OutcomesNormalizer;
use App\Models\Course;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

final readonly class CreateCourseAction
{
    public function __construct(
        private GetThumbnailUrlAction $thumbnailUrlAction,
        private CacheStore $cache,
    ) {}

    /**
     * Execute the action.
     */
    public function handle(CreateCourseData $data): void
    {
        DB::transaction(function () use ($data): void {
            $mediaToAttach       = $data->media;
            $categoriesToAttach  = $data->categories;
            $digitalAssetsAttach = $data->digital_assets;

            $valdiatedData             = $data->except('media', 'categories', 'digital_assets')->all();
            $valdiatedData['outcomes'] = $data->outcomes instanceof Optional
                ? []
                : OutcomesNormalizer::normalize($data->outcomes);
            $valdiatedData['thumbnail_url'] = $this->thumbnailUrlAction->handle($mediaToAttach);

            $course = Course::query()->create($valdiatedData);
            $course->categories()->attach($categoriesToAttach);
            $course->digitalAssets()->attach($digitalAssetsAttach);
            foreach ($mediaToAttach as $tag => $mediaIds) {
                if (is_array($mediaIds)) {
                    foreach ($mediaIds as $mediaId) {
                        $course->attachMedia($mediaId, $tag);
                    }
                }
            }
        });

        $this->cache->invalidate(CacheTag::HomePage, CacheTag::Catalog);
        StorefrontCacheInvalidated::dispatch(...StorefrontTag::catalogWith(StorefrontTag::CatalogCategories, StorefrontTag::HomeBlocks));
    }
}
