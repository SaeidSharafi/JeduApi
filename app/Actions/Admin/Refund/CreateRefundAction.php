<?php

declare(strict_types=1);

namespace App\Actions\Admin\Refund;

use App\Data\Admin\Refund\RefundCreateData;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\RefundStatusEnum;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Events\RefundCompletedEvent;
use App\Exceptions\Gateway\DigipayException;
use App\Exceptions\RefundValidationException;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\OrderStatusService;
use App\Services\Payment\Refund\RefundProcessorFactory;
use App\Services\Provisioning\EnrollmentRevocationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreateRefundAction
{
    public function __construct(
        private readonly OrderStatusService $orderStatusService,
        private readonly RefundProcessorFactory $processorFactory,
        private readonly UpdateOrderRefundedAmountAction $updateOrderRefundedAmount,
        private readonly EnrollmentRevocationService $revocations,
    ) {}

    public function handle(RefundCreateData $data): Refund
    {
        $lockKey = "refund_order_item_{$data->order_item_id}";

        return Cache::lock($lockKey, 15)->block(5, function () use ($data) {
            $orderItem = OrderItem::with(['order.payments', 'enrollment'])->findOrFail($data->order_item_id);
            $order     = $orderItem->order;

            $this->validateOrderItemIsRefundable($orderItem, $data);

            $amountPaidForItem = $this->calculateAmountPaidForItem($orderItem);
            $deductionAmount   = $this->calculateDeductionAmount($data, $orderItem->base_price_amount);
            $refundAmount      = max(0, $amountPaidForItem - $deductionAmount);

            $payment       = $this->resolvePayment($orderItem);
            $paymentMethod = $payment?->method->value ?? PaymentMethodEnum::BANK_TRANSFER->value;
            $processor     = $this->processorFactory->make($paymentMethod);

            $isImmediateCompletion = $data->status                                                     === RefundStatusEnum::COMPLETED->value;
            $requiresGateway       = $isImmediateCompletion && ! $data->skip_gateway && $paymentMethod === PaymentMethodEnum::DIGIPAY->value;

            $refund = DB::transaction(function () use ($order, $orderItem, $payment, $refundAmount, $deductionAmount, $data) {
                return Refund::create([
                    'order_id'         => $order->id,
                    'order_item_id'    => $orderItem->id,
                    'payment_id'       => $payment?->id,
                    'customer_id'      => $order->customer_id,
                    'amount'           => $refundAmount,
                    'deduction_amount' => $deductionAmount,
                    // FORCE status to processing while we talk to gateway
                    'status'              => RefundStatusEnum::PROCESSING,
                    'transaction_details' => $data->transaction_details->toArray(),
                    'refunded_at'         => null, // Not refunded yet
                    'admin_notes'         => $data->admin_notes,
                    'note'                => $data->note,
                ]);
            });

            $gatewayTrackingCode = null;
            try {
                if ($requiresGateway) {
                    $gatewayTrackingCode = $processor->process(
                        new Refund(['payment_id' => $payment?->id]),
                        $order,
                        $refundAmount,
                    );
                }
            } catch (DigipayException $e) {
                $this->markRefundFailed($refund->id, $e->getUserMessage());
                throw new RefundValidationException($e->getUserMessage());
            } catch (Throwable $e) {
                // API Failed! Mark our refund as failed so we don't try again blindly.
                $this->markRefundFailed($refund->id, $e->getMessage());
                throw $e;
            }

            try {
                $result = DB::transaction(function () use (
                    $refund, $orderItem, $order, $refundAmount, $paymentMethod,
                    $processor, $gatewayTrackingCode, $isImmediateCompletion, $data
                ) {
                    $lockedRefund = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

                    if ($lockedRefund->status === RefundStatusEnum::COMPLETED) {
                        return (object) ['refund' => $lockedRefund->fresh(), 'attemptIds' => []];
                    }

                    if ($lockedRefund->status === RefundStatusEnum::FAILED || $lockedRefund->status === RefundStatusEnum::CANCELLED) {
                        throw ValidationException::withMessages([
                            'status' => __('messages.order.refund.invalid_status_transition', [
                                'from' => $lockedRefund->status->translate(),
                                'to'   => RefundStatusEnum::COMPLETED->translate(),
                            ]),
                        ]);
                    }

                    // Update the Refund record
                    $transactionDetails = array_merge(
                        $lockedRefund->transaction_details ?? [],
                        $gatewayTrackingCode ? ['gateway_tracking_code' => $gatewayTrackingCode] : []
                    );

                    $adminNotes = $lockedRefund->admin_notes;
                    if ($data->skip_gateway && $isImmediateCompletion) {
                        $adminNotes = mb_trim(($adminNotes ?? '').PHP_EOL.__('messages.order.refund.gateway_skipped_by_admin_at', ['date' => verta()->formatDatetime()]));
                    }

                    $lockedRefund->update([
                        'status'              => $isImmediateCompletion ? RefundStatusEnum::COMPLETED : RefundStatusEnum::from($data->status),
                        'transaction_details' => $transactionDetails,
                        'refunded_at'         => $isImmediateCompletion ? now() : null,
                        'admin_notes'         => $adminNotes,
                    ]);

                    $attemptIds = [];
                    if ($isImmediateCompletion) {
                        // Process Wallet/Offline methods
                        if (! $data->skip_gateway && $paymentMethod === PaymentMethodEnum::WALLET->value) {
                            $processor->process($lockedRefund, $order, $refundAmount);
                        }
                        if (in_array($paymentMethod, [PaymentMethodEnum::BANK_TRANSFER->value, PaymentMethodEnum::MELLAT_GATEWAY->value, PaymentMethodEnum::ACECR_GATEWAY->value, PaymentMethodEnum::ACECR_LEGACY_GATEWAY->value], true)) {
                            $processor->process($lockedRefund, $order, $refundAmount);
                        }

                        // Update Order Item
                        $orderItem->total_refunded = $refundAmount;
                        $orderItem->qty_refunded   = $orderItem->qty_ordered;
                        $orderItem->status         = OrderItemStatusEnum::REFUNDED;
                        $orderItem->saveQuietly();

                        // Every refunded unit loses access: the Enrollment keeps
                        // its seat and locally blocks access until every required
                        // provider revocation has succeeded.
                        $enrollment = $orderItem->enrollment;
                        if ($enrollment) {
                            $attemptIds = $this->revocations->begin($enrollment);
                        }

                        // Update parent statuses
                        $this->orderStatusService->updateParentOrderStatus($order->fresh());
                        $this->updateOrderRefundedAmount->handle($order->fresh());

                        RefundCompletedEvent::dispatch($lockedRefund);
                    }

                    return (object) ['refund' => $lockedRefund->fresh(), 'attemptIds' => $attemptIds];
                });

            } catch (Throwable $e) {
                // CRITICAL FAILURE: Gateway succeeded, but DB failed to update to COMPLETED.
                Log::emergency('Partial Failure: Refund API succeeded but DB update failed. Record is stuck in PROCESSING state.', [
                    'refund_id'     => $refund->id,
                    'tracking_code' => $gatewayTrackingCode,
                    'error'         => $e->getMessage(),
                ]);

                // Optionally dispatch a retry job here, or just let your Reconciliation command handle it.
                throw $e;
            }

            $this->revocations->dispatchAttempts($result->attemptIds);

            return $result->refund;
        });
    }

    private function markRefundFailed(int $refundId, ?string $errorMessage = null): void
    {
        DB::transaction(function () use ($refundId, $errorMessage): void {
            $lockedRefund = Refund::query()->whereKey($refundId)->lockForUpdate()->first();
            if (! $lockedRefund) {
                return;
            }

            if ($lockedRefund->status === RefundStatusEnum::COMPLETED) {
                return;
            }

            $adminNotes = $lockedRefund->admin_notes;
            if ($errorMessage) {
                $adminNotes = mb_trim(($adminNotes ?? '').PHP_EOL.$errorMessage);
            }

            $lockedRefund->status      = RefundStatusEnum::FAILED;
            $lockedRefund->admin_notes = $adminNotes;
            $lockedRefund->save();
        });
    }

    private function resolvePayment(OrderItem $orderItem): ?Payment
    {
        return $orderItem->order->payments()
            ->where('status', PaymentStatusEnum::COMPLETED)
            ->oldest()
            ->first();
    }

    /**
     * Calculates how much has actually been paid towards a specific item.
     * This is the definitive logic for our "Single Ledger" model.
     */
    private function calculateAmountPaidForItem(OrderItem $orderItem): int
    {
        return $orderItem->paid_amount;
    }

    /**
     * Calculates the final deduction amount based on either a fixed amount or a percentage of the original price.
     */
    private function calculateDeductionAmount(RefundCreateData $data, int $originalPrice): int
    {
        if ($data->deduction_amount !== null && $data->deduction_percent !== null) {
            $dedcutionAmount = (int) floor(($originalPrice * $data->deduction_percent) / 100);
            if ($dedcutionAmount !== $data->deduction_amount) {
                throw ValidationException::withMessages([
                    'deduction_amount' => __('messages.order.refund.deduction_conflict'),
                ]);
            }

            return $data->deduction_amount;
        }
        if ($data->deduction_amount !== null) {
            return $data->deduction_amount;
        }

        if ($data->deduction_percent !== null) {
            return (int) floor(($originalPrice * $data->deduction_percent) / 100);
        }

        return 0;
    }

    /**
     * Ensures the item is in a state where it can be refunded.
     */
    private function validateOrderItemIsRefundable(OrderItem $orderItem, RefundCreateData $data): void
    {
        $order = $orderItem->order;

        if ($orderItem->bundle_purchase_id !== null) {
            throw ValidationException::withMessages([
                'order_item_id' => __('messages.order.refund.bundle_component_requires_bundle_refund'),
            ]);
        }

        if ($order->total_paid <= 0) {
            throw ValidationException::withMessages([
                'order_item_id' => __('messages.order.refund.no_completed_payments'),
            ]);
        }

        if ($orderItem->status === OrderItemStatusEnum::REFUNDED) {
            throw ValidationException::withMessages([
                'order_item_id' => __('messages.order.refund.already_refunded'),
            ]);
        }

        if ($orderItem->status === OrderItemStatusEnum::CANCELLED) {
            throw ValidationException::withMessages([
                'order_item_id' => __('messages.order.refund.not_allowed'),
            ]);
        }

        if ($orderItem->refunds()->whereNot('status', RefundStatusEnum::FAILED)->exists()) {
            throw ValidationException::withMessages([
                'order_item_id' => __('messages.order.refund.refund_request_exists'),
            ]);
        }

        // ——— Digipay partial refund gate ———
        $paymentMethod = $order->payments()
            ->where('status', PaymentStatusEnum::COMPLETED)
            ->oldest()->value('method');

        if ($paymentMethod === PaymentMethodEnum::DIGIPAY && ! config('payments.digipay.allow_partial_refund')) {
            throw new RefundValidationException(__('messages.order.refund.digipay_partial_refund_not_supported'));
        }
    }
}
