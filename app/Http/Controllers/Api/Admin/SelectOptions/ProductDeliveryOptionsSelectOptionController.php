<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\SelectOptions;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\SelectOptions\ProductDeliveryOptionSelectOptionData;
use App\Enums\Content\PublicationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\ProductDeliveryOption;
use Illuminate\Database\Eloquent\Builder;

/**
 * @group Admin - Select Options
 *
 * Retrieve product delivery options for select inputs.
 *
 * @authenticated
 */
final class ProductDeliveryOptionsSelectOptionController extends Controller
{
    /**
     * Product delivery options list
     *
     * Browsing returns only published options, because a select is choosing a
     * giftable item. An explicit `ids` lookup skips that filter so a value
     * saved before the option was archived still resolves to a label.
     *
     * @queryParam  q string The search query for filtering delivery options (match name and sku). Example: "دوره"
     * @queryParam  ids array Only return the delivery options with these ids. Used to resolve an already selected
     *     value that is outside the current page. Example: [42]
     * @queryParam  page integer The page number for pagination. Example: 2
     * @queryParam  per_page integer The number of results per page. Default is 15. Example: 10
     *
     * @responseFile 200 resources/responses/admin/select-options/product-delivery-options.json
     */
    public function __invoke(): ApiResponseInterface
    {
        $query   = request()->string('q', '');
        $perPage = request()->integer('per_page', config('app.page_size')) ?: (int) config('app.page_size');
        $ids     = array_values(array_filter(array_map('intval', request()->array('ids'))));

        $deliveryOptions = ProductDeliveryOption::query()
            ->when($ids === [], function (Builder $builder): void {
                $builder->where('status', PublicationStatusEnum::PUBLISHED);
            })
            ->when($ids !== [], function (Builder $builder) use ($ids): void {
                $builder->whereIn('id', $ids);
            })
            ->when($query->isNotEmpty(), function (Builder $builder) use ($query): void {
                $term = '%'.addcslashes((string) $query, '%_').'%';
                $builder->where(function (Builder $builder) use ($term): void {
                    $builder->whereLike('name', $term)
                        ->orWhereLike('sku', $term);
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage, ['id', 'name', 'sku'])
            ->withQueryString();

        return apiResponse()->success(
            ProductDeliveryOptionSelectOptionData::collect($deliveryOptions)
        );
    }
}
