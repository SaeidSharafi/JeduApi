<?php

declare(strict_types=1);

use Illuminate\Support\Str;

describe('shop api rate limiting', function (): void {
    beforeEach(function (): void {
        config([
            'services.shop_api.per_minute'     => 2,
            'services.shop_api.ssr_per_minute' => 4,
            'services.shop_api.ssr_ips'        => ['10.0.0.99'],
        ]);
    });

    it('throttles repeated public shop requests from one address', function (): void {
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertOk();
        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('gives the storefront server its own higher ceiling', function (): void {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99']);

        foreach (range(1, 4) as $attempt) {
            $this->getJson('/api/v1/shop/header')->assertOk();
        }

        $this->getJson('/api/v1/shop/header')->assertStatus(429);
    });

    it('counts each forwarded guest token separately behind the storefront server', function (): void {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99']);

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
