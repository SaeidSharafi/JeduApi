<?php

declare(strict_types=1);

namespace App\Actions\Shop;

use App\Data\Shop\HomePage\HomePageBlockListData;
use App\Models\HomePageBlock;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Optional;
use Throwable;

final readonly class GetHomePageBlocksListAction
{
    public function __construct(private GetHomePageBlockAction $detailAction) {}

    /**
     * @return Collection<int, HomePageBlockListData>
     */
    public function handle(bool $includeContent = false): Collection
    {
        return HomePageBlock::query()
            ->where('is_active', true)
            ->orderBy('order')
            ->orderBy('location')
            ->get()
            ->map(function (HomePageBlock $block) use ($includeContent): HomePageBlockListData {
                $detail = new Optional();

                if ($includeContent) {
                    try {
                        $detail = $this->detailAction->handle($block);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }

                return new HomePageBlockListData(
                    id: $block->id,
                    type: $block->type,
                    location: $block->location,
                    order: $block->order,
                    preset: $block->content['preset'] ?? null,
                    detail: $detail
                );
            });
    }
}
