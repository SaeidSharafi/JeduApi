<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\SelectOptions;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\SelectOptions\ProductableSelectOptionData;
use App\Enums\Product\ProductableEnum;
use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Course;
use App\Models\DigitalAsset;
use App\Models\Seminar;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * @group Admin - Select Options
 *
 * @authenticated
 * retrieve a list of productable items (courses, seminars, digital assets, bundles) for select options
 */
final class ProductableSelectOptionController extends Controller
{
    /**
     * Productable items list
     *
     * @queryParam  q string The search query for filtering productable items (match name). Example: "advanced"
     * @queryParam  types array The types of productable items to include. Possible values: course, seminar,
     *     digital_asset, bundle. Example: ["course", "seminar"]
     * @queryParam  type string The singular productable type alias. Possible values: course, seminar,
     *     digital_asset, bundle. Example: "bundle"
     * @queryParam  ids array Only return the productables with these ids. Used to resolve an already selected
     *     value that is outside the current page. Example: [42]
     * @queryParam  page integer The page number for pagination. Example: 2
     * @queryParam  per_page integer The number of results per page. Default is 15. Example: 10
     *
     * @responseFile 200 resources/responses/admin/select-options/productable.json
     */
    public function __invoke(): ApiResponseInterface
    {
        $query   = request()->string('q', '');
        $perPage = request()->integer('per_page', config('app.page_size')) ?: (int) config('app.page_size');
        $ids     = array_values(array_filter(array_map('intval', request()->array('ids'))));
        $types   = request()->array('types');
        if ($types === []) {
            $singleType = request()->string('type')->toString();
            $types      = $singleType !== '' ? [$singleType] : [
                ProductableEnum::COURSE->value,
                ProductableEnum::SEMINAR->value,
                ProductableEnum::DIGITAL_ASSET->value,
            ];
        }

        $queries = [];

        if (in_array(ProductableEnum::COURSE->value, $types)) {
            $coursesQuery = Course::query()
                ->select([
                    'id',
                    'full_name as name',
                    'slug',
                    DB::raw("'".ProductableEnum::COURSE->value."' as type"), // Add a literal 'type' column
                ])
                ->when($ids !== [], function ($q) use ($ids): void {
                    $q->whereIn('id', $ids);
                })
                ->when($query->isNotEmpty(), function ($q) use ($query): void {
                    $term = '%'.addcslashes((string) $query, '%_').'%';
                    $q->where(function ($w) use ($term): void {
                        $w->whereLike('full_name', $term)
                            ->orWhereLike('short_name', $term);
                    });
                });
            $queries[] = $coursesQuery;
        }

        // 2. Build a query for Seminars if requested
        if (in_array(ProductableEnum::SEMINAR->value, $types)) {
            $seminarsQuery = Seminar::query()
                ->select([
                    'id',
                    'full_name as name',
                    'slug',
                    DB::raw("'".ProductableEnum::SEMINAR->value."' as type"),
                ])
                ->when($ids !== [], function ($q) use ($ids): void {
                    $q->whereIn('id', $ids);
                })
                ->when($query->isNotEmpty(), function ($q) use ($query): void {
                    $term = '%'.addcslashes((string) $query, '%_').'%';
                    $q->where(function ($w) use ($term): void {
                        $w->whereLike('full_name', $term)
                            ->orWhereLike('short_name', $term);
                    });
                });
            $queries[] = $seminarsQuery;
        }

        // 3. Build a query for Digital Assets if requested
        if (in_array(ProductableEnum::DIGITAL_ASSET->value, $types)) {
            $digitalAssetsQuery = DigitalAsset::query()
                ->select([
                    'id',
                    'full_name as name',
                    'slug',
                    DB::raw("'".ProductableEnum::DIGITAL_ASSET->value."' as type"),
                ])
                ->when($ids !== [], function ($q) use ($ids): void {
                    $q->whereIn('id', $ids);
                })
                ->when($query->isNotEmpty(), function ($q) use ($query): void {
                    $term = '%'.addcslashes((string) $query, '%_').'%';
                    $q->where(function ($w) use ($term): void {
                        $w->whereLike('full_name', $term)
                            ->orWhereLike('short_name', $term);
                    });
                });
            $queries[] = $digitalAssetsQuery;
        }

        if (in_array(ProductableEnum::BUNDLE->value, $types)) {
            $bundlesQuery = Bundle::query()
                ->select([
                    'id',
                    'full_name as name',
                    'slug',
                    DB::raw("'".ProductableEnum::BUNDLE->value."' as type"),
                ])
                ->when($ids !== [], function ($q) use ($ids): void {
                    $q->whereIn('id', $ids);
                })
                ->when($query->isNotEmpty(), function ($q) use ($query): void {
                    $term = '%'.addcslashes((string) $query, '%_').'%';
                    $q->where(function ($w) use ($term): void {
                        $w->whereLike('full_name', $term)
                            ->orWhereLike('short_name', $term);
                    });
                });
            $queries[] = $bundlesQuery;
        }

        if ($queries === []) {
            return apiResponse()->success(
                ProductableSelectOptionData::collect(new LengthAwarePaginator(
                    [],
                    0,
                    $perPage,
                    options: ['path' => request()->url(), 'query' => request()->query()],
                ))
            );
        }

        // 4. Combine the queries using UNION ALL
        $firstQuery = array_shift($queries); // Start with the first query

        foreach ($queries as $unionQuery) {
            $firstQuery->unionAll($unionQuery); // Union the rest
        }

        // 5. Paginate the union as a derived table so the count spans every branch
        $productables = DB::query()
            ->fromSub($firstQuery->toBase(), 'productables')
            ->orderBy('name')
            ->orderBy('type')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        return apiResponse()->success(ProductableSelectOptionData::collect($productables));
    }
}
