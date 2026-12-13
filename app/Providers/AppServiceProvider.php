<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Cache\CacheStore;
use App\Contracts\CartIdentifier;
use App\Contracts\Integrations\ImsClientContract;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Integrations\MoodleClientContract;
use App\Contracts\Integrations\NiliroomClientContract;
use App\Contracts\Integrations\SkyroomClientContract;
use App\Contracts\Integrations\SpotPlayerClientContract;
use App\Contracts\OtpGeneratorInterface;
use App\Enums\System\MorphTypeEnum;
use App\Services\Cache\LaravelCacheStore;
use App\Services\Cart\RequestCartIdentifier;
use App\Services\DefaultOtpGenerator;
use App\Services\Discounts\DiscountHandlerRegistry;
use App\Services\Discounts\DiscountMetadataService;
use App\Services\ImportExport\SpreadsheetAuditContext;
use App\Services\Integrations\ImsService;
use App\Services\Integrations\LmsEightService;
use App\Services\Integrations\MoodleService;
use App\Services\Integrations\NiliroomService;
use App\Services\Integrations\SkyroomService;
use App\Services\Integrations\SpotPlayerService;
use App\Services\RequestDataCacheService;
use App\Services\RichText\RichTextSanitizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Intervention\Image\Image;
use LogicException;
use Plank\Mediable\Facades\ImageManipulator;
use Plank\Mediable\ImageManipulation;
use Plank\Mediable\Media;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->failIfE2EConfigurationIsEnabledInProduction();

        $this->app->bind(MoodleClientContract::class, MoodleService::class);
        $this->app->bind(LmsEightClientContract::class, LmsEightService::class);
        $this->app->bind(ImsClientContract::class, ImsService::class);
        $this->app->bind(SpotPlayerClientContract::class, SpotPlayerService::class);
        $this->app->bind(SkyroomClientContract::class, SkyroomService::class);
        $this->app->bind(NiliroomClientContract::class, NiliroomService::class);
        $this->app->bind(CacheStore::class, LaravelCacheStore::class);

        // Singleton so the per-level Symfony sanitizers are built once per
        // process instead of once per sanitized value.
        $this->app->singleton(RichTextSanitizer::class);

        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        if ($this->app->environment('e2e')) {
            $this->app->register(E2eServiceProvider::class);
        }

        $this->app->singleton(OtpGeneratorInterface::class, DefaultOtpGenerator::class);
        $this->app->singleton(DiscountHandlerRegistry::class);
        $this->app->singleton(DiscountMetadataService::class);
        $this->app->singleton(function ($app): RequestDataCacheService {
            return new RequestDataCacheService();
        });

        // Scoped: singleton per request, but fresh for each request
        // This ensures auth state is checked dynamically but token minting is stable within a request
        $this->app->scoped(CartIdentifier::class, RequestCartIdentifier::class);
        $this->app->scoped(SpreadsheetAuditContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        include_once __DIR__.'/../Helpers/helpers.php';

        RateLimiter::for('otp-initiate', function (Request $request): array {
            $maxAttempts  = (int) config('otp.rate_limiting.initiate.max_attempts', 30);
            $decayMinutes = (int) config('otp.rate_limiting.initiate.decay_minutes', 1);
            $identifier   = mb_strtolower(mb_trim((string) $request->input('identifier')));

            return [
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-initiate:ip:%s', $request->ip())),
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-initiate:id:%s:%s', $request->ip(), $identifier)),
            ];
        });

        RateLimiter::for('otp-resend', function (Request $request): array {
            $maxAttempts  = (int) config('otp.rate_limiting.resend.max_attempts', 20);
            $decayMinutes = (int) config('otp.rate_limiting.resend.decay_minutes', 1);
            $identifier   = mb_strtolower(mb_trim((string) $request->input('identifier')));

            return [
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-resend:ip:%s', $request->ip())),
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-resend:id:%s:%s', $request->ip(), $identifier)),
            ];
        });

        RateLimiter::for('otp-verify', function (Request $request): array {
            $maxAttempts  = (int) config('otp.rate_limiting.verify.max_attempts', 60);
            $decayMinutes = (int) config('otp.rate_limiting.verify.decay_minutes', 1);
            $identifier   = mb_strtolower(mb_trim((string) $request->input('identifier')));

            return [
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-verify:ip:%s', $request->ip())),
                Limit::perMinute($maxAttempts, $decayMinutes)
                    ->by(sprintf('otp-verify:id:%s:%s', $request->ip(), $identifier)),
            ];
        });

        // The storefront renders for every visitor from whatever address it
        // runs on, so it presents SHOP_STOREFRONT_SECRET instead of an address.
        // Its traffic is still bounded, and an unset secret makes the header
        // meaningless, so a leaked deployment cannot turn it into a bypass.
        RateLimiter::for('shop-api', function (Request $request): Limit {
            // Provider webhooks and gateway callbacks share the shop prefix but
            // are machine callers whose deliveries cannot be replayed: a 429
            // would drop a survey submission or a payment notification.
            if ($request->is('api/v1/shop/webhooks/*', 'api/v1/shop/payment/gateway/callback/*')) {
                return Limit::perMinute((int) config('services.shop_api.callback_per_minute', 6000))
                    ->by('shop-api:callback:'.$request->ip());
            }

            $secret    = (string) config('services.shop_api.storefront_secret');
            $presented = (string) $request->header('X-Storefront-Secret', '');

            if ($secret !== '' && hash_equals($secret, $presented)) {
                $guestToken = $request->header('X-Guest-Token');
                $identity   = is_string($guestToken) && Str::isUuid($guestToken)
                    ? 'guest:'.$guestToken
                    : 'ip:'.$request->ip();

                return Limit::perMinute((int) config('services.shop_api.storefront_per_minute', 6000))
                    ->by('shop-api:storefront:'.$identity);
            }

            // Everything else is untrusted, and the guest token there is
            // caller-supplied and rotatable: only the address is unbypassable.
            return Limit::perMinute((int) config('services.shop_api.per_minute', 120))
                ->by('shop-api:ip:'.$request->ip());
        });

        Model::preventLazyLoading(! app()->isProduction());
        Relation::enforceMorphMap(MorphTypeEnum::forMorphMap());
        // @codeCoverageIgnoreStart
        ImageManipulator::defineVariant(
            'thumb',
            ImageManipulation::make(function (
                Image $image,
                Media $originalMedia
            ): void {
                $image->cover(
                    config('mediable.image_variants.thumb.width'),
                    config('mediable.image_variants.thumb.height')
                );
            })
                ->toDirectory('thumb')
                ->matchOriginalVisibility()
                ->optimize()->outputWebpFormat(),
        );
        // @codeCoverageIgnoreEnd
    }

    private function failIfE2EConfigurationIsEnabledInProduction(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        $enabledControls = array_filter([
            'E2E_CONTROL_KEY'           => config('e2e.control_key'),
            'PAYMENT_SIMULATOR_ENABLED' => config('payments.simulator.enabled'),
        ], static fn (mixed $value): bool => $value !== null && $value !== false && $value !== '');

        if ($enabledControls !== []) {
            throw new LogicException(sprintf(
                'E2E-only configuration is not allowed in production: %s.',
                implode(', ', array_keys($enabledControls)),
            ));
        }
    }
}
