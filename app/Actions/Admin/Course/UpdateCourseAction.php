<?php

declare(strict_types=1);

namespace App\Actions\Admin\Course;

use App\Actions\Admin\GetThumbnailUrlAction;
use App\Contracts\Cache\CacheStore;
use App\Data\Admin\Course\CreateCourseData;
use App\Enums\MediaTagEnum;
use App\Enums\System\CacheTag;
use App\Enums\System\StorefrontTag;
use App\Events\StorefrontCacheInvalidated;
use App\Helpers\OutcomesNormalizer;
use App\Models\Course;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

final readonly class UpdateCourseAction
{
    public function __construct(
        private GetThumbnailUrlAction $thumbnailUrlAction,
        private CacheStore $cache,
    ) {}

    /**
     * Execute the action.
     */
    public function handle(CreateCourseData $data, Course $course): void
    {
        DB::transaction(function () use ($data, $course): void {
            $valdiatedData = $data->except('media', 'categories', 'digital_assets')->all();
            if (! $data->outcomes instanceof Optional) {
                $valdiatedData['outcomes'] = OutcomesNormalizer::normalize($data->outcomes);
            }
            $valdiatedData['thumbnail_url'] = $this->thumbnailUrlAction->handle($data->media);
            $course->update($valdiatedData);
            $course->products()->update(['slug' => $data->slug]);
            $mediaInput    = $data->media;
            $categories    = $data->categories;
            $digitalAssets = $data->digital_assets;
            $course->categories()->sync($categories);
            $course->digitalAssets()->sync($digitalAssets);

            foreach (MediaTagEnum::getAllValues() as $tag) {
                $mediaIds = $mediaInput[$tag] ?? null;
                if (is_array($mediaIds)) {
                    $course->syncMedia($mediaIds, $tag);
                }
            }
        });

        $this->cache->invalidate(CacheTag::HomePage, CacheTag::Catalog);
        StorefrontCacheInvalidated::dispatch(...StorefrontTag::catalogWith(StorefrontTag::CatalogCategories, StorefrontTag::HomeBlocks));
    }
}
