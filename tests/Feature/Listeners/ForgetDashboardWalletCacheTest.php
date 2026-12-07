<?php

declare(strict_types=1);

use App\Contracts\Cache\CacheStore;
use App\Enums\System\CacheKey;
use App\Events\RefundCompletedEvent;
use App\Models\Refund;

it('forgets the cached wallet liability block when a refund completes', function (): void {
    $cache = app(CacheStore::class);

    $cache->put(CacheKey::AdminDashboardWallet, [], ['normal_balance' => 500]);
    expect($cache->get(CacheKey::AdminDashboardWallet))->toBe(['normal_balance' => 500]);

    RefundCompletedEvent::dispatch(Refund::factory()->create());

    expect($cache->get(CacheKey::AdminDashboardWallet))->toBeNull();
});
