<?php

declare(strict_types=1);

namespace App\Actions\Admin\ProductDeliveryOption;

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;

final readonly class GetDeliveryDetailsValidationRulesAction
{
    /**
     * Execute the action.
     *
     * @param  array<string, mixed>|null  $detailsData
     * @return array<string, mixed>
     */
    public function handle(
        ?string $fulfillmentType,
        ?string $deliveryMethodString,
        ?array $detailsData,
        string $prefix = 'details'
    ): array {

        // @codeCoverageIgnoreStart
        if (isGeneratingScribeDocs()) {
            $allDetailsRules    = [];
            $detailsRulesAction = app(self::class);

            foreach (FulfillmentTypeEnum::cases() as $fulfillmentType) {
                foreach (DeliveryMethodEnum::cases() as $deliveryMethod) {
                    $rules = [];
                    if ($fulfillmentType->hasDeliveryMethod($deliveryMethod)) {
                        $dtoClass = $deliveryMethod->getDetailsDtoClass();
                        foreach ($dtoClass::getValidationRules($detailsData ?? []) as $key => $rule) {
                            $newKey         = $prefix ? "{$prefix}.{$key}" : $key;
                            $rules[$newKey] = $rule;
                        }
                    }
                    $allDetailsRules = array_merge($allDetailsRules, $rules);
                }
            }

            $sharedRules = [
                'venue'      => ['nullable', 'string', 'max:255'],
                'includes'   => ['nullable', 'array'],
                'includes.*' => ['string', 'max:255'],
            ];
            foreach ($sharedRules as $key => $rule) {
                $newKey                   = $prefix ? "{$prefix}.{$key}" : $key;
                $allDetailsRules[$newKey] = $rule;
            }

            return $allDetailsRules;
        }
        // @codeCoverageIgnoreEnd

        $fulfillmentType = FulfillmentTypeEnum::tryFrom($fulfillmentType ?? '');
        $deliveryMethod  = DeliveryMethodEnum::tryFrom($deliveryMethodString ?? '');
        if (! $deliveryMethod || ! $fulfillmentType) {
            return [];
        }
        if (! $fulfillmentType->hasDeliveryMethod($deliveryMethod)) {
            return [];
        }
        $dtoClass = $deliveryMethod->getDetailsDtoClass();

        $rules = [];
        foreach ($dtoClass::getValidationRules($detailsData ?? []) as $key => $rule) {
            $newKey         = $prefix ? "{$prefix}.{$key}" : $key;
            $rules[$newKey] = $rule;
        }
        $detailsPrefix                      = $prefix ? "{$prefix}." : '';
        $rules[$detailsPrefix.'venue']      = ['nullable', 'string', 'max:255'];
        $rules[$detailsPrefix.'includes']   = ['nullable', 'array'];
        $rules[$detailsPrefix.'includes.*'] = ['string', 'max:255'];
        $keys                               = array_merge(['ims_course_code', 'start_date', 'schedule_days', 'duration', 'venue', 'includes'], array_keys($dtoClass::getValidationRules($detailsData ?? [])));
        $rules['details']                   = ['required', 'array:'.implode(',', $keys)];

        return $rules;

    }
}
