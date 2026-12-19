<?php

declare(strict_types=1);

namespace App\Actions\Admin\Slider;

use App\Contracts\Cache\CacheStore;
use App\Data\Admin\Slider\SliderCreateData;
use App\Enums\System\CacheKey;
use App\Enums\System\StorefrontTag;
use App\Events\StorefrontCacheInvalidated;
use App\Models\Slider;
use Illuminate\Support\Facades\DB;
use Plank\Mediable\Media;

final class CreateSliderAction
{
    public function __construct(private readonly CacheStore $cache) {}

    public function handle(SliderCreateData $data): Slider
    {
        $slider = DB::transaction(function () use ($data): Slider {
            $image = null;
            if ($data->image) {
                $image = Media::find($data->image);
            }
            $sliderData = [
                ...$data->except('image', 'show_text')->toArray(),
                'image_url' => $image?->getUrl(),
                'image_alt' => $data->title,
            ];
            if ($data->show_text !== null) {
                $sliderData['show_text'] = $data->show_text;
            }
            $slider = Slider::query()->create($sliderData)->fresh();
            $slider->syncMedia($image, 'image');

            return $slider->refresh();
        });

        $this->cache->forget(CacheKey::Slider);
        StorefrontCacheInvalidated::dispatch(StorefrontTag::HomeSliders);

        return $slider;
    }
}
