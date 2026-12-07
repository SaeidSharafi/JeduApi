<?php

declare(strict_types=1);

namespace App\Actions\Admin\Order;

use App\Actions\Admin\Discounts\RecordPromotionUsageAction;
use App\Actions\Admin\Discounts\SettleCompletedOrderAction;
use App\Actions\Admin\Discounts\ValidatePromotionPerCustomerLimitAction;
use App\Actions\Admin\ProductDeliveryOption\ValidateBundleCompositionAction;
use App\Actions\Order\AbandonOrderLinesAction;
use App\Data\Admin\Order\OrderCreateData;
use App\Data\Admin\Order\OrderItemCreateData;
use App\Data\Admin\ProductDeliveryOption\ProductDeliveryOptionShowData;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Order\OrderCancellationReasonEnum;
use App\Enums\Order\OrderItemPaymentTypeEnum;
use App\Enums\Order\OrderItemStatusEnum;
use App\Enums\Order\OrderStatusEnum;
use App\Enums\Product\BundleUnavailableReasonEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Events\OrderStatusUpdatedEvent;
use App\Models\BundleComponent;
use App\Models\Order;
use App\Models\ProductDeliveryOption;
use App\Models\User;
use App\Services\BundleAvailabilityService;
use App\Services\Discounts\OrderCalculationService;
use App\Services\OrderReceiptTotals;
use App\Services\OrderStatusService;
use App\Services\ProductPriceService;
use App\Services\ProductReservationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateOrderAction
{
    public function __construct(
        private OrderCalculationService $orderCalculationService,
        private ValidateNoDuplicatePurchasesAction $validateNoDuplicatePurchases,
        private ProductPriceService $productPriceService,
        private ProductReservationService $productReservationService,
        private BundleAvailabilityService $bundleAvailability,
        private ValidatePromotionPerCustomerLimitAction $validatePromotionPerCustomerLimit,
        private RecordPromotionUsageAction $recordPromotionUsage,
        private SettleCompletedOrderAction $settleCompletedOrder,
        private CreateBundlePurchaseAction $createBundlePurchase,
        private ValidateBundleCompositionAction $validateBundleComposition,
        private OrderStatusService $orderStatusService,
        private OrderReceiptTotals $orderReceiptTotals,
        private AbandonOrderLinesAction $abandonOrderLines,
    ) {}

    /**
     * Creates an Order (a bill).
     * This action's only responsibility is to record what a customer is buying.
     * It does NOT handle payments. Payments are applied separately in a different action.
     */
    public function handle(OrderCreateData $data): Order
    {
        $context = $this->orderCalculationService->calculate($data);
        $order   = DB::transaction(function () use ($data, $context): Order {
            User::query()->whereKey($context->customer->id)->lockForUpdate()->firstOrFail();
            $initialDeliveryOptionIds = $context->items->pluck('product_delivery_option.id');
            $deliveryOptions          = ProductDeliveryOption::query()
                ->whereIn('id', $initialDeliveryOptionIds)
                ->with('product')
                ->get();
            $parentIds = $deliveryOptions
                ->filter(fn (ProductDeliveryOption $option): bool => $option->product->productable_type === ProductableEnum::BUNDLE->value)
                ->modelKeys();
            ProductDeliveryOption::query()->whereIn('id', $parentIds)->orderBy('id')->lockForUpdate()->get();
            $componentIds = BundleComponent::query()->whereIn('bundle_product_delivery_option_id', $parentIds)
                ->pluck('component_product_delivery_option_id');
            ProductDeliveryOption::query()->whereIn('id', $initialDeliveryOptionIds->merge($componentIds)->unique())
                ->orderBy('id')->lockForUpdate()->get();
            $deliveryOptions->load('product', 'bundleComponents.product');
            $this->validateNoDuplicatePurchases->handle($context->customer, $deliveryOptions);
            $context = $this->orderCalculationService->calculate($data);

            // Enforce the per-customer promotion limit for an explicitly supplied
            // coupon before anything else is reserved/created in this transaction
            // (locks the promotion row). Exhausted automatic promotions never get
            // here: the calculation has already dropped them.
            $this->validatePromotionPerCustomerLimit->handle($data->applied_coupon_code, $context->customer?->id);

            $originalInputItems = collect($data->items)->keyBy('product_delivery_option_id');
            $orderItemsData     = new Collection();
            $bundles            = new Collection();

            foreach ($context->items as $key => $calculatedItem) {
                // --- PESSIMISTIC LOCK AND RE-FETCH (PRESERVED) ---
                // This critical concurrency check remains unchanged.
                $deliveryOption = ProductDeliveryOption::query()
                    ->with([
                        'product.vendor', 'product.productable', 'product.term',
                    ])
                    ->where('id', $calculatedItem->product_delivery_option->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Fall back to the calculated item's own properties when the
                // line item was injected by a discount action (e.g. a gift) and
                // therefore has no corresponding input DTO. This keeps the
                // invariant that $originalItemData is never null.
                $originalItemData = $originalInputItems->get($deliveryOption->id)
                    ?? new OrderItemCreateData(
                        product_delivery_option_id: $calculatedItem->product_delivery_option->id,
                        payment_type: $calculatedItem->payment_type->value,
                        qty_ordered: $calculatedItem->qty,
                    );

                $this->validateItem($key, $originalItemData, $deliveryOption);

                // --- RESERVE SEAT (capacity invariant) ---
                // Seats are reserved atomically under the row lock so concurrent
                // orders can never oversell a limited-capacity delivery option.
                $this->productReservationService->reserve($deliveryOption->id, $calculatedItem->qty);

                if ($deliveryOption->product->productable_type === ProductableEnum::BUNDLE->value) {
                    $deliveryOption->load('bundleComponents.product.vendor', 'bundleComponents.product.productable', 'bundleComponents.product.term');
                    $bundles->push($deliveryOption);

                    continue;
                }

                // --- GET PRICING METADATA ---
                $priceData = $this->productPriceService->getPriceDataForOption($deliveryOption);

                // =================================================================
                // STEP 3: BUILD THE ORDER ITEM DATA FROM THE CONTEXT
                // All manual calculation is removed. We just map the results.
                // =================================================================
                // PRE_PAYMENT items do NOT receive product-level discounts in pricing_metadata.
                // A gift line is fully discounted through its cart-level discount_amount, so
                // counting the product's own discount as well would double the receipt discount.
                $isPrePayment = $calculatedItem->payment_type === OrderItemPaymentTypeEnum::PRE_PAYMENT;
                $isGift       = $calculatedItem->is_gift;

                $basePriceAmount       = $calculatedItem->product_delivery_option->price * $calculatedItem->qty;
                $paidAmount            = max(0, $calculatedItem->total);
                $productDiscountAmount = ($isPrePayment || $isGift) ? 0 : $priceData->discount_amount * $calculatedItem->qty;
                $totalDiscountAmount   = $isPrePayment ? 0 : max(0, $basePriceAmount - $paidAmount);
                // `discount_amount` is the key the receipt totals read
                // (`OrderItem::productDiscountAmount()`), so a gift must zero
                // this one too — otherwise its featured-price discount is
                // subtracted on top of the 100% cart discount.
                $metadataDiscountAmount = $isGift ? 0 : $priceData->discount_amount;

                $orderItemsData->push([
                    'product_delivery_option_id' => $calculatedItem->product_delivery_option->id,
                    'vendor_id'                  => $deliveryOption->product->vendor_id,
                    'qty_ordered'                => $calculatedItem->qty,
                    'name'                       => $deliveryOption->product->name,
                    'sku'                        => $deliveryOption->sku,
                    'product_data_snapshot_json' => ProductDeliveryOptionShowData::from($deliveryOption)->toArray(),
                    'payment_type'               => $calculatedItem->payment_type,
                    'status'                     => OrderItemStatusEnum::PENDING->value,
                    // ALWAYS base price from product_delivery_option table, NO discounts
                    'price'                         => $calculatedItem->product_delivery_option->price,
                    'discount_amount'               => $calculatedItem->discount_amount,
                    'total'                         => $calculatedItem->total, // This is the final value AFTER discount
                    'applied_discount_details_json' => ! empty($calculatedItem->applied_discount_details)
                        ? $calculatedItem->applied_discount_details
                        : null,
                    // PRE_PAYMENT: no discount metadata, FULL_PAYMENT: full discount metadata
                    'pricing_metadata' => $isPrePayment ? [
                        'original_price'          => $priceData->original_price,
                        'base_price_amount'       => $basePriceAmount,
                        'paid_amount'             => $paidAmount,
                        'product_discount_amount' => 0,
                        'cart_discount_amount'    => 0,
                        'total_discount_amount'   => $totalDiscountAmount,
                        'discount_type'           => null,
                        'discount_amount'         => 0,
                        'discount_percentage'     => null,
                    ] : [
                        'original_price'          => $priceData->original_price,
                        'base_price_amount'       => $basePriceAmount,
                        'paid_amount'             => $paidAmount,
                        'product_discount_amount' => $productDiscountAmount,
                        'cart_discount_amount'    => $calculatedItem->discount_amount,
                        'total_discount_amount'   => $totalDiscountAmount,
                        'discount_type'           => $isGift ? null : $priceData->discount_type,
                        'discount_amount'         => $metadataDiscountAmount,
                        'discount_percentage'     => $isGift ? null : $priceData->discount_percentage,
                    ],
                    'prepayment_amount' => $deliveryOption->prepayment_amount,
                    'tax_amount'        => 0, // Placeholder
                ]);
            }
            $grandTotal = $context->calculateGrandTotal();

            // The receipt's goods total is the catalogue value before any
            // discount: standalone lines at their base price and Bundle lines
            // at their component base value. `calculateSubtotal()` is the
            // as-if-full-payment value (after product discounts), so it cannot
            // serve as the receipt row that `total_discount` is subtracted from.
            $baseSubtotal = $this->orderReceiptTotals->subtotal(
                $orderItemsData->all(),
                $bundles->map(
                    fn (ProductDeliveryOption $bundle): int => (int) $bundle->bundleComponents->sum('price')
                )->all(),
            );

            // Persist the outside-shop part of a deposit line once, from the
            // same line data the order items are built from. It never changes
            // afterwards, so no payload has to load items to render it.
            $prepaymentRemainder = $this->orderReceiptTotals->prepaymentRemainder($orderItemsData->all());

            $order = Order::create([
                'increment_id'     => Order::generateIncrementId(),
                'status'           => $data->status,
                'cancelled_at'     => $data->status === OrderStatusEnum::CANCELLED->value ? now() : null,
                'cancelled_reason' => $data->status === OrderStatusEnum::CANCELLED->value
                    ? OrderCancellationReasonEnum::ADMIN
                    : null,
                'customer_id'            => $context->customer->id,
                'customer_email'         => $context->customer->email,
                'customer_phone'         => $context->customer->phone,
                'customer_first_name'    => $context->customer->first_name,
                'customer_last_name'     => $context->customer->last_name,
                'customer_snapshot_json' => $context->customer->toArray(),
                'total_item_count'       => $context->items->count(),
                'total_qty_ordered'      => $context->items->sum('qty'),

                // --- TOTALS CALCULATED FROM CONTEXT (SINGLE SOURCE OF TRUTH) ---
                'grand_total'          => $grandTotal,
                'subtotal'             => $baseSubtotal,
                'prepayment_remainder' => $prepaymentRemainder,
                'discount_amount'      => $context->calculateTotalDiscount(),
                'tax_amount'           => 0,

                // --- AUDIT TRAIL FOR CART DISCOUNTS ---
                'applied_cart_discounts_json' => ! empty($context->applied_cart_discounts)
                    ? $context->applied_cart_discounts
                    : null,

                // --- REWARDS EARNED BY THIS ORDER (executed on completion) ---
                'reward_intents_json' => ! empty($context->reward_intents)
                    ? $context->reward_intents
                    : null,

                'applied_coupon_code' => $context->triggered_by_coupon_code, // Get code from context
                'admin_notes'         => $data->admin_notes,
            ]);

            $order->items()->createMany($orderItemsData->all());
            foreach ($bundles as $bundle) {
                $this->createBundlePurchase->handle($order, $bundle);
            }
            $order->refresh();

            // An order created directly as cancelled or failed never collects
            // its bill, so the lines it just reserved are abandoned exactly as
            // a cancellation abandons them.
            if (in_array($order->status, [OrderStatusEnum::CANCELLED, OrderStatusEnum::FAILED], true)) {
                $this->abandonOrderLines->handle($order);
            }

            // Record one usage slot per applied Promotion — the pending slot
            // holds the per-customer allowance until completion/cancellation.
            $this->recordPromotionUsage->handle($order);

            // An order created directly as COMPLETED never passes through
            // OrderStatusService, so settle its usage counters and rewards here.
            // Both steps are internally idempotent.
            if ($order->status === OrderStatusEnum::COMPLETED) {
                // An order created directly as COMPLETED also skips the payment
                // path, so materialize its enrollments before announcing it.
                $this->orderStatusService->completeItems($order);
                $order->refresh()->load('items.enrollment');
                $this->settleCompletedOrder->handle($order);
                OrderStatusUpdatedEvent::dispatch($order);
            }

            return $order->fresh();

        });

        return $order->load('items', 'payments', 'enrollments');
    }

    /**
     * Groups all validation logic for a single item.
     *
     * @throws ValidationException
     */
    private function validateItem(int $key, object $itemData, ProductDeliveryOption $deliveryOption): void
    {
        if ($deliveryOption->status             !== PublicationStatusEnum::PUBLISHED
            || $deliveryOption->product->status !== PublicationStatusEnum::PUBLISHED
        ) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.order.item_not_available',
                    ['product' => $deliveryOption->name]),
            ]);
        }

        if ($deliveryOption->product->productable_type === ProductableEnum::BUNDLE->value) {
            $status = $this->bundleAvailability->bundlePurchaseStatus($deliveryOption, $itemData->composition_version, $itemData->qty_ordered);
            if (! $status['available']) {
                if ($status['reason'] === BundleUnavailableReasonEnum::VERSION_CHANGED) {
                    throw ValidationException::withMessages([
                        "items.{$key}" => __('messages.product.bundle_changed'),
                    ]);
                }
                if ($status['reason'] === BundleUnavailableReasonEnum::CAPACITY_EXCEEDED) {
                    throw ValidationException::withMessages([
                        "items.{$key}" => __('messages.order.insufficient_capacity', [
                            'product'   => $deliveryOption->name,
                            'available' => $status['remaining'],
                        ]),
                    ]);
                }
                throw ValidationException::withMessages([
                    "items.{$key}" => __('messages.order.item_not_available', ['product' => $deliveryOption->name]),
                ]);
            }
            if ($itemData->qty_ordered !== 1 || $itemData->payment_type !== OrderItemPaymentTypeEnum::FULL_PAYMENT->value) {
                throw ValidationException::withMessages([
                    "items.{$key}" => __('messages.order.prepayment_not_available', ['product' => $deliveryOption->name]),
                ]);
            }
            $this->validateBundleComposition->handle($deliveryOption, $deliveryOption->bundleComponents
                ->map(fn (ProductDeliveryOption $component): array => [
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->getRelation('pivot')->allocation,
                ])->all());
        }

        // Check registration window (Gap #3 fix)
        $now = now();
        if ($deliveryOption->registration_start_date && $now->lt($deliveryOption->registration_start_date)) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.product.registration_not_started', ['name' => $deliveryOption->name]),
            ]);
        }
        if ($deliveryOption->registration_end_date && $now->gt($deliveryOption->registration_end_date)) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.product.registration_ended', ['name' => $deliveryOption->name]),
            ]);
        }

        // Check content availability window (Gap #4 fix)
        if ($deliveryOption->available_from && $now->lt($deliveryOption->available_from)) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.product.not_available_yet', ['name' => $deliveryOption->name]),
            ]);
        }
        if ($deliveryOption->available_to && $now->gt($deliveryOption->available_to)) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.product.no_longer_available', ['name' => $deliveryOption->name]),
            ]);
        }
        if ($deliveryOption->capacity !== null) {
            $enrolledCount = $deliveryOption->enrolled_count;
            $reservedCount = $deliveryOption->reserved_count;
            $totalOccupied = $enrolledCount + $reservedCount;
            if (($totalOccupied + $itemData->qty_ordered) > $deliveryOption->capacity) {
                $available = max(0, $deliveryOption->capacity - $totalOccupied);
                throw ValidationException::withMessages([
                    "items.{$key}" => __('messages.order.insufficient_capacity', [
                        'product'   => $deliveryOption->name,
                        'available' => $available,
                    ]),
                ]);
            }
        }

        if (! $deliveryOption->allow_multiple_quantity && $itemData->qty_ordered > 1) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.order.quantity_not_allowed',
                    ['product' => $deliveryOption->name]),
            ]);
        }

        // --- Validate Payment Intent ---
        // If admin chose 'pre_payment', make sure the product allows it.
        if ($itemData->payment_type === OrderItemPaymentTypeEnum::PRE_PAYMENT->value
            && ($deliveryOption->fulfillment_type             === FulfillmentTypeEnum::COMPOSITE
                || $deliveryOption->product->productable_type === ProductableEnum::BUNDLE->value
                || ! $deliveryOption->is_prepayment_available)
        ) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.order.prepayment_not_available', [
                    'product' => $deliveryOption->name,
                ]),
            ]);
        }

        // The deposit may not exceed the catalogue price: it would bill more than
        // the course is worth and break the receipt invariant (the remainder is
        // clamped at 0). Checked after the payment-intent rules so an order that
        // cannot be a deposit at all still reports that reason first.
        if ($itemData->payment_type === OrderItemPaymentTypeEnum::PRE_PAYMENT->value
            && (int) $deliveryOption->prepayment_amount > (int) $deliveryOption->price
        ) {
            throw ValidationException::withMessages([
                "items.{$key}" => __('messages.order.deposit_exceeds_price', [
                    'product' => $deliveryOption->name,
                ]),
            ]);
        }
    }
}
