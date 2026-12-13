<?php

declare(strict_types=1);

use App\Models\Category;

describe('shop route binding', function (): void {
    it('answers 404 for a non-numeric cart item id instead of a database error', function (): void {
        $this->putJson('/api/v1/shop/cart/items/abc', [
            'payment_type' => 'full_payment',
            'quantity'     => 1,
        ])->assertNotFound();
    });

    it('answers 404 for a non-numeric home page block id', function (): void {
        $this->getJson('/api/v1/shop/home-page-blocks/abc')->assertNotFound();
    });

    it('still resolves a slug-bound route whose value mixes letters and digits', function (): void {
        Category::factory()->create(['slug' => 'alpha-2024']);

        $this->getJson('/api/v1/shop/categories/alpha-2024')
            ->assertOk()
            ->assertJsonPath('data.slug', 'alpha-2024');
    });
});
