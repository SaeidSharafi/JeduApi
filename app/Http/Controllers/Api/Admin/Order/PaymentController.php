<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Order;

use App\Actions\Admin\Payment\CreatePaymentAction;
use App\Actions\Admin\Payment\DeletePaymentAction;
use App\Actions\Admin\Payment\UpdatePaymentAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Payment\PaymentCreateData;
use App\Data\Admin\Payment\PaymentData;
use App\Data\Admin\Payment\PaymentUpdateData;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @group Admin - Payments
 *
 * Handles payment management for orders.
 * This controller allows administrators to view, create, update, and delete payments associated with orders.
 *
 * @authenticated
 */
final class PaymentController extends Controller
{
    /**
     * Display a listing of the payments for a specific order.
     *
     * @responseFile 201 resources/responses/admin/payment/index.json
     */
    public function index(Order $order): ApiResponseInterface
    {
        Gate::authorize('view', $order);
        $payments = $order->payments()
            ->latest()
            ->get();

        return apiResponse()->success(PaymentData::collect($payments));
    }

    /**
     * Store a newly created payment for an order.
     *
     * For single-step payments (Wallet, Bank Transfer), the payment is completed immediately.
     * For multi-step payments (Online Gateway), returns redirect information for customer.
     *
     * @responseFile 201 resources/responses/admin/payment/process-result.json
     * @responseFile 403 resources/responses/403.json
     */
    public function store(Request $request, PaymentCreateData $data, Order $order, CreatePaymentAction $action): ApiResponseInterface
    {
        Gate::authorize('create', Order::class);

        /** @var \App\Models\Staff $admin */
        $admin = auth('staff')->user();

        $result = $action->handle($order, $data, $admin, $request->ip(), $request->userAgent());

        // Return different response based on whether redirect is required
        return apiResponse()->created([
            'payment'           => PaymentData::from($result->payment),
            'requires_redirect' => $result->requiresRedirect(),
            'redirect_url'      => $result->redirect_url,
            'redirect_data'     => $result->redirect_data,
            'redirect_method'   => $result->redirect_method,
        ]);
    }

    /**
     * Display the specified payment for an order.
     *
     *
     * @responseFile 200 resources/responses/admin/payment/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 403 resources/responses/403.json
     */
    public function show(Order $order, Payment $payment): ApiResponseInterface
    {
        Gate::authorize('view', $order);
        $this->ensurePaymentBelongsToOrder($order, $payment);

        return apiResponse()->success(PaymentData::from($payment));
    }

    /**
     * Update the specified payment for an order.
     *
     *
     *
     * @responseFile 200 resources/responses/admin/payment/show.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 403 resources/responses/403.json
     */
    public function update(PaymentUpdateData $request, Order $order, Payment $payment, UpdatePaymentAction $action): ApiResponseInterface
    {
        Gate::authorize('update', $order);
        $this->ensurePaymentBelongsToOrder($order, $payment);
        $payment = $action->handle($order, $payment, $request);

        return apiResponse()->success(PaymentData::from($payment));
    }

    /**
     * Remove the specified payment from an order.
     *
     *
     *
     * @response 204 scenario="successful deletion"
     *
     * @responseFile 404 resources/responses/404.json
     * @responseFile 403 resources/responses/403.json
     */
    public function destroy(Order $order, Payment $payment, DeletePaymentAction $action): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('delete', $order);
        $this->ensurePaymentBelongsToOrder($order, $payment);
        $action->handle($order, $payment);

        return apiResponse()->noContentJson();
    }

    private function ensurePaymentBelongsToOrder(Order $order, Payment $payment): void
    {
        if ($payment->order_id !== $order->id) {
            throw new NotFoundHttpException();
        }
    }
}
