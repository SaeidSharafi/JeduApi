<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Contracts\Cache\CacheStore;
use App\Enums\System\CacheKey;
use App\Events\RefundCompletedEvent;

/**
 * Drops the cached wallet-liability block when a refund completes.
 *
 * A wallet refund credits a wallet (`WalletRefundProcessor`), so the normal and
 * gift balances the admin dashboard reports change at that moment. Without this
 * the block stays stale until its TTL runs out.
 */
final class ForgetDashboardWalletCache
{
    public function __construct(private readonly CacheStore $cache) {}

    public function handle(RefundCompletedEvent $event): void
    {
        $this->cache->forget(CacheKey::AdminDashboardWallet);
    }
}
