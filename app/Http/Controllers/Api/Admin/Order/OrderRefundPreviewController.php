<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Order;

use App\Actions\Admin\Refund\RefundOrderAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Refund\RefundPreviewQueryData;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Refund;
use Illuminate\Support\Facades\Gate;

/**
 * @group Admin - Refunds
 *
 * @subgroup Order Refunds
 *
 * APIs for refunding an entire order at once.
 */
final class OrderRefundPreviewController extends Controller
{
    /**
     * Preview the refund of the entire order.
     *
     * Runs the same discovery and deduction policy as the refund itself and
     * returns the per-unit and per-line `deduction_amount` and `refund_amount`
     * the submitted deduction would produce. It creates nothing.
     *
     * @responseFile resources/responses/admin/refund/preview.json
     * @responseFile 403 resources/responses/403.json
     * @responseFile 422 resources/responses/admin/refund/store-422.json
     */
    public function __invoke(
        RefundPreviewQueryData $query,
        Order $order,
        RefundOrderAction $action,
    ): ApiResponseInterface {
        Gate::authorize('create', Refund::class);

        return apiResponse()->success(
            $action->preview($order, $query->deduction_amount, $query->deduction_percent),
        );
    }
}
