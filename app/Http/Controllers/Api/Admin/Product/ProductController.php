<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Product;

use App\Actions\Admin\Product\CreateProductAction;
use App\Actions\Admin\Product\DeleteProductAction;
use App\Actions\Admin\Product\UpdateProductAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Product\ProductCreateData;
use App\Data\Admin\Product\ProductData;
use App\Data\Admin\Product\ProductListItemData;
use App\Data\Admin\Product\ProductUpdateData;
use App\Enums\Content\PublicationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * @group Admin - Product Management
 *
 * APIs for managing products in the admin panel.
 *
 * @authenticated Staff
 */
final class ProductController extends Controller
{
    /**
     * Display a listing of the products.
     *
     * @queryParam filter[name] string Filter by product name. Example: Book
     * @queryParam filter[short_name] string Filter by product short name. Example: BK
     * @queryParam filter[is_visible] boolean Filter by visibility. Example: 1
     * @queryParam filter[is_featured] boolean Filter by featured status. Example: 0
     * @queryParam filter[status] string Filter by publication status. Example: published
     * @queryParam filter[productable_type] string Filter by productable type. Allowed values:`course`, `seminar`, `digital_asset`, `bundle`.
     * @queryParam sort string Sort by a field. Allowed values: created_at, updated_at, name, short_name, status, is_visible, is_featured. Prefix with '-' for descending order. Example: -created_at
     * @queryParam page integer Page number for pagination. Example: 2
     * @queryParam perPage integer Number of results per page. Example: 15
     *
     * @responseFile 200 resources/responses/admin/product/index.json
     */
    public function index(): ApiResponseInterface
    {
        Gate::authorize('view-any', Product::class);
        $products = QueryBuilder::for(Product::class)
            ->allowedIncludes(['productableWithAllRelations', 'term'])
            ->allowedFilters([
                'name', 'short_name',
                AllowedFilter::exact('is_visible'),
                AllowedFilter::exact('is_featured'),
                AllowedFilter::exact('status'),
                AllowedFilter::exact('productable_type'),
            ])
            ->allowedSorts(['created_at', 'updated_at', 'name', 'short_name', 'status', 'is_visible', 'is_featured'])
            ->defaultSort('-created_at')
            ->withCount($this->reviewRequiredCountClosure())
            // Price and capacity are option aggregates; the list shows them so
            // staff do not have to open each product's option list to see them.
            ->withCount([
                'productDeliveryOptions as published_options_count' => fn (Builder $options): Builder => $options->where('status', PublicationStatusEnum::PUBLISHED->value),
            ])
            ->withSum([
                'productDeliveryOptions as capacity_total' => fn (Builder $options): Builder => $options->where('status', PublicationStatusEnum::PUBLISHED->value),
            ], 'capacity')
            ->withSum([
                'productDeliveryOptions as capacity_used' => fn (Builder $options): Builder => $options->where('status', PublicationStatusEnum::PUBLISHED->value),
            ], 'enrolled_count')
            ->with(['term', 'productable', 'vendor', 'productPrice'])
            ->paginate(request()->integer('per_page', config('app.page_size')))
            ->through(function (Product $product): Product {
                $product->setAttribute('review_required', $product->review_required_count > 0);

                return $product;
            })
            ->withQueryString();

        return apiResponse()->success(ProductListItemData::collect($products));
    }

    /**
     * Store a newly created product in storage.
     *
     * @responseFile 201 resources/responses/admin/product/show.json
     * @responseFile 422 resources/responses/422.json
     */
    public function store(ProductCreateData $data, CreateProductAction $action): ApiResponseInterface
    {
        Gate::authorize('create', Product::class);
        $product = $action->handle($data);
        $product->load(['productableWithAllRelations', 'term', 'categories:id']);

        return apiResponse()->created(data: ProductData::from($product), model: Product::class);
    }

    /**
     * Display the specified product.
     *
     * @responseFile 200 resources/responses/admin/product/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     */
    public function show(Product $product): ApiResponseInterface
    {
        Gate::authorize('view', $product);
        $this->markBundleReviewState($product);
        $product->load(['productableWithAllRelations', 'term', 'categories:id']);

        return apiResponse()->success(
            ProductData::from($product)->toArray()
        );
    }

    /**
     * Update the specified product in storage.
     *
     * @responseFile 200 resources/responses/admin/product/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     */
    public function update(ProductUpdateData $data, Product $product, UpdateProductAction $action): ApiResponseInterface
    {
        Gate::authorize('update', $product);
        $product = $action->handle($data, $product);
        $product->load(['productableWithAllRelations', 'term', 'categories:id']);

        return apiResponse()->updated(
            ProductData::from($product)->toArray(),
            model: Product::class
        );
    }

    /**
     * Remove the specified product from storage.
     *
     * @response 204
     *
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     */
    public function destroy(Product $product, DeleteProductAction $action): JsonResponse
    {
        Gate::authorize('delete', $product);
        $action->handle($product);

        return apiResponse()->noContentJson();
    }

    /**
     * @return array<string, Closure>
     */
    private function reviewRequiredCountClosure(): array
    {
        return [
            'productDeliveryOptions as review_required_count' => fn ($query) => $query->whereNotNull('bundle_review_required_at'),
        ];
    }

    private function markBundleReviewState(Product $product): Product
    {
        $product->loadCount($this->reviewRequiredCountClosure());
        $product->setAttribute('review_required', $product->review_required_count > 0);

        return $product;
    }
}
