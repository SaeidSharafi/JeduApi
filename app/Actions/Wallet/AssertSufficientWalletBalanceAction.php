<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Models\User;

/**
 * Pre-flight guard for any flow that is about to debit a wallet.
 *
 * The debit itself stays authoritative inside
 * {@see RecordWalletTransactionAction}, which locks the
 * wallet row. This guard exists so a request that cannot possibly be funded is
 * rejected before the flow creates an order or a pending payment attempt.
 */
final readonly class AssertSufficientWalletBalanceAction
{
    public function __construct(private AssertWalletActiveAction $assertWalletActive) {}

    /**
     * @throws WalletInsufficientBalanceException
     */
    public function execute(User $user, int $requiredAmount): void
    {
        // Query the wallet instead of reading a possibly stale loaded relation:
        // long-lived test/queue processes may hold a user whose `wallet` was
        // eager-loaded before a top-up.
        $wallet = $this->assertWalletActive->execute($user);

        $availableBalance = $wallet?->getAvailableBalance() ?? 0;

        if ($availableBalance >= $requiredAmount) {
            return;
        }

        throw new WalletInsufficientBalanceException(
            availableBalance: $availableBalance,
            requiredBalance: $requiredAmount,
            shortfall: $requiredAmount - $availableBalance,
        );
    }
}
