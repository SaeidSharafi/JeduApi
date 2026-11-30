<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Payment\PreparePendingPaymentAction;
use App\Contracts\Payment\PendingPaymentPreparerContract;
use App\Services\Payment\AcecrGatewayPaymentProcessor;
use App\Services\Payment\AcecrLegacyGatewayPaymentProcessor;
use App\Services\Payment\BankTransferPaymentProcessor;
use App\Services\Payment\Digipay\DigipayAdminService;
use App\Services\Payment\Digipay\DigipayAuthenticator;
use App\Services\Payment\Digipay\DigipayClient;
use App\Services\Payment\Digipay\DigipayConfigRepository;
use App\Services\Payment\DigipayPaymentProcessor;
use App\Services\Payment\MellatGatewayPaymentProcessor;
use App\Services\Payment\PaymentProcessorFactory;
use App\Services\Payment\SimulatorPaymentProcessor;
use App\Services\Payment\WalletPaymentProcessor;
use Illuminate\Support\ServiceProvider;

final class PaymentServiceProvider extends ServiceProvider
{
    public const PAYMENT_PROCESSOR_TAG = 'payment.processors';

    /**
     * Register services.
     */
    public function register(): void
    {
        // Bind the pending-payment preparer contract to its concrete action
        $this->app->bind(PendingPaymentPreparerContract::class, PreparePendingPaymentAction::class);

        // 1. Register each individual processor as a singleton
        $this->app->singleton(WalletPaymentProcessor::class);
        $this->app->singleton(BankTransferPaymentProcessor::class);
        $this->app->singleton(MellatGatewayPaymentProcessor::class);
        $this->app->singleton(AcecrGatewayPaymentProcessor::class);
        $this->app->singleton(AcecrLegacyGatewayPaymentProcessor::class);
        $this->app->singleton(DigipayConfigRepository::class);
        $this->app->singleton(DigipayAuthenticator::class);
        $this->app->singleton(DigipayClient::class);
        $this->app->singleton(DigipayAdminService::class);
        $this->app->singleton(DigipayPaymentProcessor::class);
        if ($this->app->environment('e2e') && config('payments.simulator.enabled')) {
            $this->app->singleton(SimulatorPaymentProcessor::class);
        }

        $this->app->tag([
            WalletPaymentProcessor::class,
            BankTransferPaymentProcessor::class,
            MellatGatewayPaymentProcessor::class,
            AcecrGatewayPaymentProcessor::class,
            AcecrLegacyGatewayPaymentProcessor::class,
            DigipayPaymentProcessor::class,
            ...($this->app->environment('e2e') && config('payments.simulator.enabled')
                ? [SimulatorPaymentProcessor::class]
                : []),
        ], self::PAYMENT_PROCESSOR_TAG);

        $this->app->singleton(function ($app): PaymentProcessorFactory {
            return new PaymentProcessorFactory($app->tagged(self::PAYMENT_PROCESSOR_TAG));
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
