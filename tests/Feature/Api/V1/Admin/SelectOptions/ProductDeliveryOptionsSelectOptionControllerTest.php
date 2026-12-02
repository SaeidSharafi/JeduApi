<?php

declare(strict_types=1);

use App\Enums\Content\PublicationStatusEnum;
use App\Http\Controllers\Api\Admin\SelectOptions\ProductDeliveryOptionsSelectOptionController;
use App\Models\ProductDeliveryOption;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(ProductDeliveryOptionsSelectOptionController::class);

describe('Admin Product Delivery Option Select Option API', function (): void {
    beforeEach(function (): void {
        $this->authorized_user();
    });

    it('returns only published options when browsing', function (): void {
        $published = ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::PUBLISHED->value,
        ]);
        ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::DRAFT->value,
        ]);
        ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::ARCHIVED->value,
        ]);

        $response = $this->getJson(
            route('api.v1.admin.select-option.product-delivery-options')
        );

        $response->assertOk();
        $response->assertJsonCount(1, 'data.data');
        $response->assertJsonPath('data.data.0.id', $published->id);
        $response->assertJsonStructure([
            'data' => [
                'current_page',
                'data' => [
                    '*' => [
                        'id',
                        'title',
                        'subtitle',
                    ],
                ],
                'per_page',
                'total',
            ],
        ]);
    });

    it('resolves an archived option by id', function (): void {
        $archived = ProductDeliveryOption::factory()->create([
            'status' => PublicationStatusEnum::ARCHIVED->value,
            'name'   => 'دوره آرشیو شده',
        ]);

        // The admin panel sends a one-element array as a repeated key.
        $response = $this->getJson(
            '/api/v1/admin/select-option/product-delivery-options?ids='.$archived->id
        );

        $response->assertOk();
        $response->assertJsonCount(1, 'data.data');
        $response->assertJsonPath('data.data.0.id', $archived->id);
        $response->assertJsonPath('data.data.0.title', 'دوره آرشیو شده');
    });

    it('matches options by name or sku', function (): void {
        ProductDeliveryOption::factory()->create(['name' => 'دوره جامع', 'sku' => 'AAA-1']);
        ProductDeliveryOption::factory()->create(['name' => 'کارگاه دیگر', 'sku' => 'TARGET-2']);

        $bySku = $this->getJson(
            route('api.v1.admin.select-option.product-delivery-options', ['q' => 'TARGET'])
        );
        $bySku->assertOk();
        $bySku->assertJsonCount(1, 'data.data');
        $bySku->assertJsonPath('data.data.0.subtitle', 'TARGET-2');

        $byName = $this->getJson(
            route('api.v1.admin.select-option.product-delivery-options', ['q' => 'جامع'])
        );
        $byName->assertOk();
        $byName->assertJsonCount(1, 'data.data');
        $byName->assertJsonPath('data.data.0.title', 'دوره جامع');
    });

});
