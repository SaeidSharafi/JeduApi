<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Enrollment;

use App\Actions\Admin\Enrollment\DeleteEnrollmentAction;
use App\Actions\Admin\Enrollment\UpdateEnrollmentAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Enrollment\EnrollmentData;
use App\Data\Admin\Enrollment\EnrollmentListItemData;
use App\Data\Admin\Enrollment\EnrollmentUpdateData;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * @group Admin - Enrollment
 *
 * @subgroup Enrollments
 *
 * APIs for managing enrollments in the admin panel.
 *
 * @authenticated
 */
final class EnrollmentController extends Controller
{
    /**
     * Display a listing of the enrollments.
     *
     * @queryParam filter[enrollment_status] string Filter by enrollment status.
     *             available values: `awaiting_payment`, `active`, `suspended`, `expired`, `cancelled`. Example: active
     * @queryParam filter[revocation_status] string Filter by external provider revocation status, so the panel can build a revocation work queue.
     *             available values: `pending`, `failed`, `manual_action_required`, `revoked`. Example: manual_action_required
     * @queryParam filter[customer_id] string Filter by customer ID. Example: 1
     * @queryParam filter[order_id] string Filter by order ID. Example: 1
     * @queryParam filter[product_id] string Filter by product ID. Repeat the parameter to accept several. Example: 1
     * @queryParam filter[product_delivery_option_id] string Filter by the enrolled product delivery option. Repeat the parameter to accept several. Example: 3
     * @queryParam filter[productable_type] string Filter by what the product wraps: course, seminar, digital_asset or bundle. Example: course
     * @queryParam filter[productable_id] string Filter by the underlying course, seminar, digital asset or bundle. Pair it with productable_type. Example: 2
     * @queryParam filter[product_search] string Search a product name, delivery-option name or SKU in one term. Example: پایتون
     * @queryParam sort string Sort by a field. Allowed values: created_at, enrollment_status, access_start_date. Prefix with '-' for descending order (e.g., -created_at).
     * @queryParam page integer Page number for pagination. Example: 2
     * @queryParam per_page integer Number of results per page. Example: 15
     *
     * @responseFile resources/responses/admin/enrollment/index.json
     */
    public function index(): ApiResponseInterface
    {
        Gate::authorize('viewAny', Enrollment::class);
        $enrollments = QueryBuilder::for(Enrollment::class)
            ->allowedFilters([
                AllowedFilter::exact('enrollment_status'),
                AllowedFilter::exact('revocation_status'),
                AllowedFilter::exact('customer_id'),
                AllowedFilter::exact('order_id'),
                AllowedFilter::callback('product_id', function ($query, $value): void {
                    $query->whereHas('productDeliveryOption', function ($query) use ($value): void {
                        $query->whereIn('product_id', Arr::wrap($value));
                    });
                }),
                AllowedFilter::callback('product_delivery_option_id', function ($query, $value): void {
                    $query->whereIn('product_delivery_option_id', Arr::wrap($value));
                }),
                AllowedFilter::callback('productable_type', function ($query, $value): void {
                    $query->whereHas('productDeliveryOption', function ($query) use ($value): void {
                        $query->whereHas('product', function ($query) use ($value): void {
                            $query->whereIn('productable_type', Arr::wrap($value));
                        });

                    });
                }),
                AllowedFilter::callback('productable_id', function ($query, $value): void {
                    $query->whereHas('productDeliveryOption', function ($query) use ($value): void {
                        $query->whereHas('product', function ($query) use ($value): void {
                            $query->whereIn('productable_id', Arr::wrap($value));
                        });
                    });
                }),
                AllowedFilter::callback('product_search', function ($query, $value): void {
                    $term = mb_trim((string) $value);

                    if ($term === '') {
                        return;
                    }

                    $like = '%'.$term.'%';

                    $query->whereHas('productDeliveryOption', function ($query) use ($like): void {
                        $query
                            ->where('name', 'like', $like)
                            ->orWhere('sku', 'like', $like)
                            ->orWhereHas('product', fn ($products) => $products->where('name', 'like', $like));
                    });
                }),
            ])
            ->allowedSorts(['created_at', 'enrollment_status', 'access_start_date'])
            ->defaultSort('-created_at')
            ->with([
                'order.items.vendor',
                'order.payments',
                'customer',
                'productDeliveryOption.product.term',
                'productDeliveryOption.product.productable',
                'orderItem.vendor',
            ])
            ->paginate(request()->integer('per_page', config('app.page_size')));

        return apiResponse()->success(EnrollmentListItemData::collect($enrollments));
    }

    /**
     * Display the specified enrollment.
     *
     * @responseFile resources/responses/admin/enrollment/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     */
    public function show(Enrollment $enrollment): ApiResponseInterface
    {
        Gate::authorize('view', $enrollment);
        $enrollment->load([
            'order.items.vendor',
            'order.payments',
            'customer',
            'productDeliveryOption.product.term',
            'productDeliveryOption.product.productable',
            'orderItem.vendor',
        ]);

        return apiResponse()->success(EnrollmentData::from($enrollment));
    }

    /**
     * Update the specified enrollment.
     *
     * @responseFile resources/responses/admin/enrollment/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     * @responseFile 403 resources/responses/403.json
     */
    public function update(EnrollmentUpdateData $data, Enrollment $enrollment, UpdateEnrollmentAction $action): ApiResponseInterface
    {
        Gate::authorize('update', $enrollment);
        $enrollment = $action->handle($enrollment, $data);
        $enrollment->load([
            'order.items.vendor',
            'order.payments',
            'customer',
            'productDeliveryOption.product.term',
            'productDeliveryOption.product.productable',
            'orderItem.vendor',
        ]);

        return apiResponse()->success(EnrollmentData::from($enrollment));
    }

    /**
     * Remove the specified enrollment.
     *
     * @response 204
     *
     * @responseFile 404 resources/responses/404.json
     * @responseFile 403 resources/responses/403.json
     */
    public function destroy(Enrollment $enrollment, DeleteEnrollmentAction $action): JsonResponse
    {
        Gate::authorize('delete', $enrollment);
        $action->handle($enrollment);

        return apiResponse()->noContentJson();
    }
}
