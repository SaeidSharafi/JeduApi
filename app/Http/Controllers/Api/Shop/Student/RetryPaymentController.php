<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Payment\BuildPaymentResponseAction;
use App\Actions\Shop\RetryOrderPaymentAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Shop\Student\Order\RetryOrderPaymentData;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * @group Shop - Student - Orders
 *
 * @authenticated
 */
final class RetryPaymentController extends Controller
{
    /**
     * Retry payment for a pending order.
     *
     * This endpoint allows customers to retry payment on orders that are still PENDING
     * with failed or incomplete payment attempts. The order must belong to the authenticated
     * user and have an outstanding balance. A wallet retry is checked against the wallet
     * balance first; an unfunded wallet returns 422 (`wallet_balance`) before a payment is created.
     * A previous unresolved attempt is shown as a warning in the UI but never blocks
     * another attempt; the bank verification step remains the only place a payment settles.
     *
     * @responseFile 200 scenario="gateway redirect required" resources/responses/shop/order/retry-payment.json
     * @responseFile 200 scenario="payment completed without gateway redirect" resources/responses/shop/payment/retry-payment-successful.json
     * @responseFile 422 scenario="validation rejected before payment processing" resources/responses/shop/payment/retry-validation-error.json
     * @responseFile 422 scenario="wallet balance shortfall before payment attempt" resources/responses/shop/payment/retry-wallet-shortfall-error.json
     * @responseFile 422 scenario="wallet is inactive" resources/responses/shop/payment/retry-wallet-inactive-error.json
     * @responseFile 409 scenario="saved order payment rejected" resources/responses/shop/payment/order-payment-conflict.json
     * @responseFile 502 scenario="gateway initiation rejected" resources/responses/shop/payment/order-gateway-rejected.json
     * @responseFile 504 scenario="gateway timeout; outcome unknown" resources/responses/shop/payment/order-gateway-timeout.json
     * @responseFile 500 scenario="unexpected processing failure with saved recovery data" resources/responses/shop/payment/order-processing-error.json
     */
    public function __invoke(
        Request $request,
        string $incrementId,
        RetryOrderPaymentData $data,
        RetryOrderPaymentAction $action,
        BuildPaymentResponseAction $responseAction,
    ): ApiResponseInterface {
        $user = Auth::guard('user')->user();

        // Find the order (must belong to authenticated user)
        $order = $user->orders()
            ->where('increment_id', $incrementId)
            ->firstOrFail();

        // Process payment retry
        $result = $action->handle(
            order: $order,
            paymentMethod: $data->payment_method,
            amountToPay: $order->grand_total,
            actor: $user,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return apiResponse()->success($responseAction->initiationResponse($result), $responseAction->initiationMessage($result));
    }
}
