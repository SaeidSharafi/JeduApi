<?php

declare(strict_types=1);

use App\Data\Admin\SelectOptions\CategorySelectOptionData;
use App\Http\Controllers\Api\Admin\SelectOptions\CategorySelectOptionController;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(CategorySelectOptionController::class);
mutates(CategorySelectOptionData::class);

describe('Admin Category Select Option API', function (): void {
    it('returns filtered category select options', function (): void {
        $this->authorized_user();
        App\Models\Category::factory()->count(3)->create();
        App\Models\Category::factory()->create([
            'name'     => 'TestCategory',
            'slug'     => 'test-category',
            'icon_url' => 'http://example.com/icon.png',
        ]);
        $response = $this->getJson(
            route('api.v1.admin.select-option.categories', ['q' => 'TestCategory'])
        );

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'current_page',
                'data' => [
                    '*' => [
                        'id',
                        'title',
                        'subtitle',
                        'image_url',
                    ],
                ],
                'per_page',
                'total',
            ],
        ]);
        $response->assertJsonFragment([
            'title'     => 'TestCategory',
            'subtitle'  => 'test-category',
            'image_url' => 'http://example.com/icon.png',
        ]);
    });

    it('returns only the category with the requested id', function (): void {
        $this->authorized_user();
        $wanted = App\Models\Category::factory()->create(['name' => 'Selected Category']);
        App\Models\Category::factory()->count(3)->create();

        // The admin panel sends a one-element array as a repeated key.
        $response = $this->getJson('/api/v1/admin/select-option/categories?ids='.$wanted->id);

        $response->assertOk();
        $response->assertJsonCount(1, 'data.data');
        $response->assertJsonPath('data.data.0.id', $wanted->id);
    });

    it('returns empty data if no match', function (): void {
        $this->authorized_user();
        $response = $this->getJson(
            route('api.v1.admin.select-option.categories', ['q' => 'NoSuchCategory'])
        );
        $response->assertOk();
        $response->assertJsonCount(0, 'data.data');
    });

    it('matches categories by a partial name or slug', function (): void {
        $this->authorized_user();
        App\Models\Category::factory()->create(['name' => 'TestCategory Extra', 'slug' => 'test-extra']);
        App\Models\Category::factory()->create(['name' => 'Something Else', 'slug' => 'my-category-slug']);
        App\Models\Category::factory()->create(['name' => 'Unrelated', 'slug' => 'unrelated']);

        $response = $this->getJson(
            route('api.v1.admin.select-option.categories', ['q' => 'Category'])
        );

        $response->assertOk();
        $response->assertJsonCount(2, 'data.data');
        $response->assertJsonFragment(['title' => 'TestCategory Extra']);
        $response->assertJsonFragment(['subtitle' => 'my-category-slug']);
    });
});
