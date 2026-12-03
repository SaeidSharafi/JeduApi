<?php

declare(strict_types=1);

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Models\Product;
use App\Models\Seminar;
use App\Models\Teacher;
use Tests\Support\Traits\ProductTestTrait;

describe('Seminar API', function (): void {
    uses(ProductTestTrait::class);
    it('uses the canonical outcomes when present and preserves legacy seminar outcomes_json', function (): void {
        $product = Product::factory()
            ->withDeliveryOptions(1)
            ->withSeminar(Seminar::factory()->create([
                'outcomes'      => ['Canonical'],
                'outcomes_json' => ['outcome1' => 'Legacy'],
            ]))
            ->create();

        $this->getJson(route('api.v1.shop.seminars.show', ['product' => $product->slug]))
            ->assertOk()
            ->assertJsonPath('data.outcomes', ['Canonical'])
            ->assertJsonPath('data.outcomes_json', ['outcome1' => 'Legacy']);
    });

    it('normalizes legacy outcomes on the detail endpoint without changing outcomes_json', function (mixed $storedOutcomes, array $expected): void {
        $product = Product::factory()
            ->withDeliveryOptions(1)
            ->withSeminar(Seminar::factory()->create(['outcomes_json' => $storedOutcomes, 'outcomes' => null]))
            ->create();

        $response = $this->getJson(route('api.v1.shop.seminars.show', ['product' => $product->slug]));
        $response->assertOk()
            ->assertJsonStructure(['data' => ['outcomes', 'outcomes_json']]);

        $responseData = $response->json('data');
        expect($responseData['outcomes'])->toBe($expected)
            ->and($responseData['outcomes_json'])->toBe($storedOutcomes);
    })->with('legacy seminar outcomes');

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

dataset('legacy seminar outcomes', [
    'list'            => [['  Learn  ', '', 'Learn', 'Build'], ['Learn', 'Build']],
    'outcomes object' => [['outcomes' => ['One', ' Two ']], ['One', 'Two']],
    'numbered keys'   => [['outcome1' => ' Alpha ', 'outcome2' => '', 'outcome3' => 'Beta'], ['Alpha', 'Beta']],
    'null'            => [null, []],
]);
