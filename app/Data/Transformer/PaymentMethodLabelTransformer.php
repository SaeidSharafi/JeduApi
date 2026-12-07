<?php

declare(strict_types=1);

namespace App\Data\Transformer;

use App\Enums\Payment\PaymentMethodEnum;
use App\Services\Payment\GatewayService;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;

/**
 * Emits a payment method as `{value, label}` with the configured gateway name.
 *
 * The enum translation is a fallback only: a gateway renamed in admin settings
 * must not keep its old hardcoded name in payment history while the checkout
 * gateway list shows the new one.
 */
final class PaymentMethodLabelTransformer implements Transformer
{
    public function transform(DataProperty $property, mixed $value, TransformationContext $context): mixed
    {
        /** @var PaymentMethodEnum $value */
        return [
            'value' => $value->value,
            'label' => app(GatewayService::class)->labelFor($value),
        ];
    }
}
