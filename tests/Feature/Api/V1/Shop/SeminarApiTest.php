<?php

declare(strict_types=1);

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\Product;
use App\Models\Teacher;
use Tests\Support\Traits\ProductTestTrait;

describe('Seminar API', function (): void {
    uses(ProductTestTrait::class);
    it('returns teachers on seminar detail responses', function (): void {
        $product = Product::factory()->withDeliveryOptions(1)->withSeminar()->create();
        $teacher = Teacher::factory()->create(['title' => 'مدرس ارشد']);
        $option  = $product->productDeliveryOptions()->firstOrFail();
        $option->teachers()->detach();
        $option->teachers()->attach($teacher->id, ['sort_order' => 0]);

        $this->getJson(route('api.v1.shop.seminars.show', ['product' => $product->slug]))
            ->assertOk()
            ->assertJsonPath('data.teachers.0.uuid', (string) $teacher->uuid)
            ->assertJsonPath('data.teachers.0.title', 'مدرس ارشد')
            ->assertJsonPath('data.teachers.0.delivery_options.0.uuid', (string) $option->uuid);
    });

    it('get a specific seminar by slug', function (): void {
        $product = Product::factory()
            ->withDeliveryOptions(realData: [
                [
                    'fulfillment_type' => FulfillmentTypeEnum::ONLINE_SERVICE,
                    'delivery_method'  => DeliveryMethodEnum::LMS_MOODLE,
                    'price'            => 1000000,
                ],
                [
                    'fulfillment_type' => FulfillmentTypeEnum::IN_PERSON_SERVICE,
                    'delivery_method'  => DeliveryMethodEnum::IN_PERSON,
                    'price'            => 3000000,
                ],
            ])
            ->withSeminar()
            ->create();
        $curriculum = [['title' => 'آغاز', 'lessons' => [['title' => 'مقدمه']]]];
        $product->productable->update(['curriculum' => $curriculum]);

        $response = $this->getJson(route('api.v1.shop.seminars.show', ['product' => $product->slug]));

        $response->assertStatus(200);

        $responseData = $response->json('data');
        expect($responseData['slug'])->toBe($product->slug)
            ->and($responseData['curriculum'])->toBe($curriculum)
            ->and($responseData['full_name'])->toBe($product->name)
            ->and($responseData['excerpt'])->toBe($product->short_description)
            ->and(count($responseData['delivery_options']))->toBe(2)
            ->and(collect($responseData['delivery_options'])->pluck('price_data.current_price')->sort()->values()->all())
            ->toBe([1000000, 3000000]);
    });
});

it('exposes the vendor name and logo on seminar detail', function (): void {
    $product = Product::factory()->withDeliveryOptions(1)->withSeminar()->create();
    $vendor  = $product->vendor;

    $this->getJson(route('api.v1.shop.seminars.show', ['product' => $product->slug]))
        ->assertOk()
        ->assertJsonPath('data.vendor.id', $vendor->id)
        ->assertJsonPath('data.vendor.name', $vendor->name)
        ->assertJsonPath('data.vendor.logo_url', $vendor->logo_url);
});
