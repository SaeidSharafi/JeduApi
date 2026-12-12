<?php

declare(strict_types=1);

use App\Data\Admin\Product\ProductIdentityData;
use App\Enums\System\MorphTypeEnum;
use App\Models\OrderItem;

mutates(ProductIdentityData::class);

describe('ProductIdentityData', function (): void {
    it('reads the legacy flat order-item snapshot', function (): void {
        $item = new OrderItem([
            'product_delivery_option_id' => 7,
            'name'                       => 'دوره پایتون مقدماتی - پاییز ۱۴۰۳',
            'sku'                        => 'SKU-7',
            'product_data_snapshot_json' => [
                'pdo_name'     => 'دسترسی آنلاین (SpotPlayer)',
                'product_name' => 'دوره پایتون مقدماتی - پاییز ۱۴۰۳',
                'product_type' => 'Course',
            ],
        ]);

        $identity = ProductIdentityData::fromOrderItem($item);

        expect($identity->productable_type)->toBe(MorphTypeEnum::COURSE)
            ->and($identity->product_delivery_option_name)->toBe('دسترسی آنلاین (SpotPlayer)')
            ->and($identity->product_name)->toBe('دوره پایتون مقدماتی - پاییز ۱۴۰۳')
            ->and($identity->product_delivery_option_sku)->toBe('SKU-7');
    });

    it('reads the ProductDeliveryOptionShowData snapshot shape', function (): void {
        $item = new OrderItem([
            'product_delivery_option_id' => 8,
            'name'                       => 'وبینار نجوم - تابستان ۱۴۰۴',
            'sku'                        => 'SKU-8',
            'product_data_snapshot_json' => [
                'name'    => 'شرکت در وبینار آنلاین',
                'sku'     => 'SKU-8',
                'product' => [
                    'product_type' => ['value' => 'seminar', 'label' => 'سمینار'],
                    'product_data' => ['id' => 42, 'full_name' => 'سمینار آنلاین اکتشافات فضایی'],
                ],
            ],
        ]);

        $identity = ProductIdentityData::fromOrderItem($item);

        expect($identity->productable_type)->toBe(MorphTypeEnum::SEMINAR)
            ->and($identity->productable_name)->toBe('سمینار آنلاین اکتشافات فضایی')
            ->and($identity->productable_id)->toBe(42)
            ->and($identity->product_delivery_option_name)->toBe('شرکت در وبینار آنلاین');
    });

    it('falls back to the purchase record when neither an option nor a snapshot exists', function (): void {
        $item = new OrderItem([
            'product_delivery_option_id' => 9,
            'name'                       => 'دوره بازاریابی دیجیتال - بهار ۱۴۰۴',
            'sku'                        => 'SKU-9',
            'product_data_snapshot_json' => [],
        ]);

        $identity = ProductIdentityData::fromOrderItem($item);

        expect($identity->product_name)->toBe('دوره بازاریابی دیجیتال - بهار ۱۴۰۴')
            ->and($identity->product_delivery_option_sku)->toBe('SKU-9')
            ->and($identity->product_id)->toBeNull()
            ->and($identity->productable_type)->toBeNull();
    });
});
