<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Exceptions\Wallet\WalletNotActive;
use App\Models\User;
use App\Models\Wallet;

final readonly class AssertWalletActiveAction
{
    public function execute(User $user): ?Wallet
    {
        $wallet = $user->wallet()->first();

        if ($wallet !== null && ! $wallet->isActive()) {
            throw new WalletNotActive();
        }

        return $wallet;
    }
}
