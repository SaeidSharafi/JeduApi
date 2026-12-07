<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Actions\Shop\Payment\BuildPaymentResponseAction;
use App\Contracts\ApiResponseInterface;
use App\Exceptions\Wallet\WalletInsufficientBalanceException;
use App\Exceptions\Wallet\WalletNotActive;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final readonly class ShopPaymentOutcomeResponse
{
    public function __construct(private BuildPaymentResponseAction $buildResponse) {}

    public function validationFailure(Request $request, ValidationException $exception): ?ApiResponseInterface
    {
        if (! $this->isPaymentRoute($request)) {
            return null;
        }

        return apiResponse()->validationErrors(
            $exception->errors(),
            data: $this->buildResponse->handle(
                exception: $exception,
                order: $this->authorizedRetryOrder($request),
            ),
        );
    }

    public function walletFailure(
        Request $request,
        WalletInsufficientBalanceException|WalletNotActive $exception,
    ): ?ApiResponseInterface {
        if (! $this->isPaymentRoute($request)) {
            return null;
        }

        $metadata = $exception instanceof WalletInsufficientBalanceException
            ? [
                'available_balance' => $exception->availableBalance,
                'required_balance'  => $exception->requiredBalance,
                'shortfall'         => $exception->shortfall,
            ]
            : [];

        $errorKey = $exception instanceof WalletInsufficientBalanceException ? 'wallet_balance' : 'wallet';

        return apiResponse()->error(
            message: $exception->getMessage(),
            status: 422,
            errors: [$errorKey => $exception->getMessage()],
            data: $this->buildResponse->handle(
                exception: $exception,
                order: $this->authorizedRetryOrder($request),
            ),
            metadata: $metadata,
        );
    }

    private function isPaymentRoute(Request $request): bool
    {
        return $request->routeIs(
            'api.v1.shop.checkout',
            'api.v1.shop.wallet.topup',
            'api.v1.shop.student.orders.retry-payment',
        );
    }

    private function authorizedRetryOrder(Request $request): ?Order
    {
        if (! $request->routeIs('api.v1.shop.student.orders.retry-payment')) {
            return null;
        }

        return $request->user('user')?->orders()
            ->where('increment_id', $request->route('incrementId', $request->route('increment_id')))
            ->first();
    }
}
