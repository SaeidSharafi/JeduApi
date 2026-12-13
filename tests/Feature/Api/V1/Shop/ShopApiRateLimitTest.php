<?php

declare(strict_types=1);

use Illuminate\Support\Str;

describe('shop api rate limiting', function (): void {
    beforeEach(function (): void {
        config([
            'services.shop_api.per_minute'            => 2,
            'services.shop_api.storefront_per_minute' => 4,
            'services.shop_api.storefront_secret'     => 'test-storefront-secret',
        ]);
    });

    it('throttles repeated public shop requests from one address', function (): void {
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('gives the storefront its own higher ceiling', function (): void {
        $this->withHeader('X-Storefront-Secret', 'test-storefront-secret');

        foreach (range(1, 4) as $attempt) {
            $this->getJson('/api/v1/shop/header')->assertOk();
        }

        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('counts each forwarded guest token separately behind the storefront', function (): void {
        $this->withHeader('X-Storefront-Secret', 'test-storefront-secret');

        $first  = (string) Str::uuid();
        $second = (string) Str::uuid();

        foreach ([$first, $first, $first, $first] as $token) {
            $this->withHeader('X-Guest-Token', $token)
                ->getJson('/api/v1/shop/header')
                ->assertOk();
        }

        $this->withHeader('X-Guest-Token', $first)
            ->getJson('/api/v1/shop/header')
            ->assertStatus(429);

        $this->withHeader('X-Guest-Token', $second)
            ->getJson('/api/v1/shop/header')
            ->assertOk();
    });

    it('does not honour a wrong storefront secret', function (): void {
        $this->withHeader('X-Storefront-Secret', 'not-the-secret');

        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('ignores the storefront header when no secret is configured', function (): void {
        config(['services.shop_api.storefront_secret' => null]);

        $this->withHeader('X-Storefront-Secret', 'anything');

        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('leaves machine callbacks above the browsing ceiling but still bounded', function (): void {
        config(['services.shop_api.callback_per_minute' => 4]);

        // The browsing ceiling is 2, so reaching the fourth response proves the
        // callback bucket — not the browse bucket — is the one being spent.
        foreach (range(1, 4) as $attempt) {
            $this->getJson('/api/v1/shop/payment/gateway/callback/'.Str::uuid())
                ->assertNotFound();
        }

        $this->getJson('/api/v1/shop/payment/gateway/callback/'.Str::uuid())
            ->assertStatus(429);
    });
});
