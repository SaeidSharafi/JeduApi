<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Order;

use App\Actions\Admin\Order\CreateOrderAction;
use App\Actions\Admin\Order\DeleteOrderAction;
use App\Actions\Admin\Order\UpdateOrderAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Order\OrderCreateData;
use App\Data\Admin\Order\OrderData;
use App\Data\Admin\Order\OrderListItemData;
use App\Data\Admin\Order\OrderUpdateData;
use App\Enums\Payment\PaymentStatusEnum;
use App\Filters\OrderPaymentStatusFilter;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * @group Admin - Orders
 *
 * APIs for managing orders in the admin panel.
 *
 * @authenticated
 */
final class OrderController extends Controller
{
    /**
     * Display a listing of the orders.
     *
     * @queryParam filter[status] string Filter by order status. Example: completed
     * @queryParam filter[payment_status] string Filter by the computed order payment status (derived from the order lifecycle, completed payments and refunds). Allowed values: pending, partially_paid, paid, refunded, partially_refunded, cancelled. Unknown values return no orders. Example: paid
     * @queryParam filter[payment_attempt_status] string Filter by the status of the order's payment attempts, not the order payment status. Allowed values: pending, completed, failed. Example: failed
     * @queryParam filter[customer_first_name] string Filter by customer's first name. Example: John
     * @queryParam filter[customer_last_name] string Filter by customer's last name. Example: Doe
     * @queryParam filter[customer_email] string Filter by customer's email. Example: John@example.com
     * @queryParam filter[customer_phone] string Filter by customer's phone number. Example: +1234567890
     * @queryParam filter[increment_id] string Filter by order increment ID. Example: 1001
     * @queryParam filter[product_name] string Filter by item name in the order. Example: Widget
     * @queryParam filter[product_sku] string Filter by item SKU in the order. Example: SKU123
     * @queryParam filter[product_search] string Search a product name, delivery-option name or SKU in one term. Example: پایتون
     * @queryParam filter[product_id] int Filter by the catalog product the purchased option belongs to. Example: 12
     * @queryParam filter[product_delivery_option_id] int Filter by the purchased product delivery option. Repeat the parameter to accept several. Example: 34
     * @queryParam filter[productable_type] string Filter by what the product wraps: course, seminar, digital_asset or bundle. Example: course
     * @queryParam filter[productable_id] int Filter by the underlying course, seminar, digital asset or bundle. Pair it with productable_type. Example: 7
     * @queryParam sort string Sort by a field. Allowed values: created_at. Prefix with '-' for descending order (e.g.,
     *     -created_at).
     * @queryParam page integer Page number for pagination. Example: 2
     * @queryParam per_page integer Number of results per page. Example: 15
     *
     * @responseParam data.data.*.total_product_discount integer Sum of product-level discounts (featured prices, auto-promotions) across all items.
     * @responseParam data.data.*.total_discount integer Combined total of all discounts (product-level + cart-level).
     * @responseParam data.data.*.prepayment_remainder integer Course value of a prepayment order that the shop does not collect (information, not debt).
     *
     * @responseFile 200 resources/responses/admin/order/index.json
     */
    public function index(): ApiResponseInterface
    {
        Gate::authorize('view-any', Order::class);
        $orders = QueryBuilder::for(Order::class)
            ->allowedFilters([
                'customer_first_name',
                'customer_last_name', 'customer_email',
                'customer_phone',
                'increment_id',
                AllowedFilter::exact('status'),
                AllowedFilter::exact('customer_id'),
                AllowedFilter::custom('payment_status', new OrderPaymentStatusFilter()),
                AllowedFilter::exact('payment_attempt_status', 'payments.status'),
                AllowedFilter::partial('product_name', 'items.name'),
                AllowedFilter::partial('product_sku', 'items.sku'),
                AllowedFilter::callback('product_search', function (Builder $query, mixed $value): void {
                    $term = mb_trim((string) $value);

                    if ($term === '') {
                        return;
                    }

                    $like = '%'.$term.'%';

                    $query->where(function (Builder $outer) use ($like): void {
                        $outer
                            ->whereHas('items', fn (Builder $items): Builder => $items->where('name', 'like', $like)->orWhere('sku', 'like', $like))
                            ->orWhereHas('items.productDeliveryOption', fn (Builder $options): Builder => $options->where('name', 'like', $like)->orWhere('sku', 'like', $like))
                            ->orWhereHas('items.productDeliveryOption.product', fn (Builder $products): Builder => $products->where('name', 'like', $like));
                    });
                }),
                AllowedFilter::callback('product_id', function (Builder $query, mixed $value): void {
                    $query->whereHas(
                        'items.productDeliveryOption',
                        fn (Builder $options): Builder => $options->whereIn('product_id', Arr::wrap($value)),
                    );
                }),
                AllowedFilter::callback('product_delivery_option_id', function (Builder $query, mixed $value): void {
                    $query->whereHas(
                        'items',
                        fn (Builder $items): Builder => $items->whereIn('product_delivery_option_id', Arr::wrap($value)),
                    );
                }),
                AllowedFilter::callback('productable_type', function (Builder $query, mixed $value): void {
                    $query->whereHas(
                        'items.productDeliveryOption.product',
                        fn (Builder $products): Builder => $products->whereIn('productable_type', Arr::wrap($value)),
                    );
                }),
                AllowedFilter::callback('productable_id', function (Builder $query, mixed $value): void {
                    $query->whereHas(
                        'items.productDeliveryOption.product',
                        fn (Builder $products): Builder => $products->whereIn('productable_id', Arr::wrap($value)),
                    );
                }),
            ])
            ->allowedSorts(['created_at', 'payments.status'])
            ->defaultSort('-created_at')
            ->with([
                'items.vendor',
                'items.enrollment',
                'items.productDeliveryOption.product.productable',
                'payments',
            ])
            ->withSum([
                'payments as completed_payments_sum_amount' => function (Builder $query): void {
                    $query->where('status', PaymentStatusEnum::COMPLETED);
                },
            ], 'amount')
            ->paginate(request()->integer('per_page', config('app.page_size')));

        return apiResponse()->success(OrderListItemData::collect($orders));
    }

    /**
     * Store a newly created order.
     *
     * @responseFile 201 resources/responses/admin/order/show.json
     * @responseFile 422 resources/responses/422.json
     * @responseFile 403 resources/responses/403.json
     *
     * @responseParam data.subtotal integer Catalogue value of all commercial lines before any discount (standalone base prices and Bundle base value).
     * @responseParam data.balance_due integer Amount the customer still owes the shop: grand_total minus completed payments, zero for a closed order.
     * @responseParam data.prepayment_remainder integer Course value of a prepayment order that the shop does not collect (information, not debt).
     * @responseParam data.total_refunded integer Total amount already refunded for the order.
     * @responseParam data.total_product_discount integer Sum of product-level discounts (featured prices, auto-promotions) across all items.
     * @responseParam data.total_cart_discount integer Total cart-level discount (coupon) applied to the order.
     * @responseParam data.total_discount integer Combined total of all discounts (product-level + cart-level).
     * @responseParam data.items.*.original_price integer Base price of the product delivery option before any product-level discounts.
     * @responseParam data.items.*.base_price_amount integer Immutable base value for this line, equal to the delivery-option price multiplied by quantity.
     * @responseParam data.items.*.paid_amount integer Immutable amount paid for this line, used as the refund ceiling.
     * @responseParam data.items.*.product_discount_amount integer Product-level discount amount for this item, multiplied by qty_ordered. Zero for pre-payment items.
     * @responseParam data.items.*.total_discount_amount integer Total discount on this item (product_discount_amount + discount_amount combined).
     */
    public function store(OrderCreateData $data, CreateOrderAction $action): ApiResponseInterface
    {
        Gate::authorize('create', Order::class);
        $order = $action->handle($data);

        return apiResponse()->created(OrderData::fromModel($order));
    }

    /**
     * Display the specified order.
     *
     * @responseFile 200 resources/responses/admin/order/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     *
     * @responseParam data.subtotal integer Catalogue value of all commercial lines before any discount (standalone base prices and Bundle base value).
     * @responseParam data.balance_due integer Amount the customer still owes the shop: grand_total minus completed payments, zero for a closed order.
     * @responseParam data.prepayment_remainder integer Course value of a prepayment order that the shop does not collect (information, not debt).
     * @responseParam data.total_refunded integer Total amount already refunded for the order.
     * @responseParam data.total_product_discount integer Sum of product-level discounts (featured prices, auto-promotions) across all items.
     * @responseParam data.total_cart_discount integer Total cart-level discount (coupon) applied to the order. Alias for discount_amount for clarity.
     * @responseParam data.total_discount integer Combined total of all discounts (product-level + cart-level).
     * @responseParam data.items.*.original_price integer Base price of the product delivery option before any product-level discounts.
     * @responseParam data.items.*.base_price_amount integer Immutable base value for this line, equal to the delivery-option price multiplied by quantity.
     * @responseParam data.items.*.paid_amount integer Immutable amount paid for this line, used as the refund ceiling.
     * @responseParam data.items.*.product_discount_amount integer Product-level discount amount (featured price / auto-promotion) for this item, multiplied by qty_ordered. Zero for pre-payment items.
     * @responseParam data.items.*.total_discount_amount integer Total discount on this item (product_discount_amount + discount_amount combined).
     */
    public function show(Order $order): ApiResponseInterface
    {
        Gate::authorize('view', $order);

        return apiResponse()->success(OrderData::fromModel($order));
    }

    /**
     * Update the specified order.
     *
     * @responseFile 200 resources/responses/admin/order/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     * @responseFile 403 resources/responses/403.json
     *
     * @responseParam data.subtotal integer Catalogue value of all commercial lines before any discount (standalone base prices and Bundle base value).
     * @responseParam data.balance_due integer Amount the customer still owes the shop: grand_total minus completed payments, zero for a closed order.
     * @responseParam data.prepayment_remainder integer Course value of a prepayment order that the shop does not collect (information, not debt).
     * @responseParam data.total_refunded integer Total amount already refunded for the order.
     * @responseParam data.total_product_discount integer Sum of product-level discounts (featured prices, auto-promotions) across all items.
     * @responseParam data.total_cart_discount integer Total cart-level discount (coupon) applied to the order.
     * @responseParam data.total_discount integer Combined total of all discounts (product-level + cart-level).
     * @responseParam data.items.*.original_price integer Base price of the product delivery option before any product-level discounts.
     * @responseParam data.items.*.base_price_amount integer Immutable base value for this line, equal to the delivery-option price multiplied by quantity.
     * @responseParam data.items.*.paid_amount integer Immutable amount paid for this line, used as the refund ceiling.
     * @responseParam data.items.*.product_discount_amount integer Product-level discount amount for this item, multiplied by qty_ordered. Zero for pre-payment items.
     * @responseParam data.items.*.total_discount_amount integer Total discount on this item (product_discount_amount + discount_amount combined).
     */
    public function update(OrderUpdateData $data, Order $order, UpdateOrderAction $action): ApiResponseInterface
    {
        Gate::authorize('update', $order);
        $order = $action->handle($data, $order);

        return apiResponse()->success(OrderData::fromModel($order));
    }

    /**
     * Remove the specified order.
     *
     * @response 204
     *
     * @responseFile 404 resources/responses/404.json
     * @responseFile 403 resources/responses/403.json
     */
    public function destroy(Order $order, DeleteOrderAction $action): JsonResponse
    {
        Gate::authorize('delete', $order);
        $action->handle($order);

        return apiResponse()->noContentJson();
    }
}
