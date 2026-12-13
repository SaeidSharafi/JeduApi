<?php

declare(strict_types=1);

use App\Contracts\ApiResponseInterface;
use App\Exceptions\CustomValidationException;
use App\Exceptions\Gateway\MellatException;
use App\Exceptions\RefundGatewayException;
use App\Exceptions\RefundValidationException;
use App\Http\Middleware\AdminAuditMiddleware;
use App\Http\Middleware\AuthenticateTokenFromCookie;
use App\Http\Middleware\E2eResetGuard;
use App\Http\Middleware\EnsureNumericRouteBindingsMiddleware;
use App\Http\Middleware\ProfileCheckMiddleware;
use App\Http\Middleware\ThrottlePasswordLogin;
use App\Http\Responses\ShopPaymentOutcomeResponse;
use App\Services\ImportExport\SpreadsheetAuditContext;
use App\Services\ImportExport\SpreadsheetAuditLogger;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('discounts:reindex-all')
            ->hourly()
            ->withoutOverlapping();
        $schedule->command('post:publish')
            ->everyTenMinutes()
            ->withoutOverlapping();

        // Price indexing and featured price checks
        $schedule->command('prices:check-expired-featured')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // Full price reindex (both JSON cache AND price index table)
        $schedule->command('prices:index-all')
            ->twiceDailyAt(2, 14, 3)
            ->withoutOverlapping();

        $schedule->command('products:index-availability')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('imports:cleanup-artifacts')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('horizon:snapshot')
            ->everyFiveMinutes()
            ->onOneServer()
            ->withoutOverlapping();

        // One window, two owners. orders:cancel-abandoned owns attempts on
        // PENDING orders: it cancels the inactive order and cascades its open
        // attempts as ORDER_CLOSED. payments:expire-pending owns everything else
        // (wallet top-ups with no order, PROCESSING orders, and terminal orders
        // whose cascade was missed), so the two never race for the same row.
        // Both read config('order.abandonment_minutes') when no option is given.
        $schedule->command('orders:cancel-abandoned')
            ->everyTenMinutes()
            ->withoutOverlapping();
        $schedule->command('payments:expire-pending')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // Reclaim expired unspent gift balance daily
        $schedule->command('wallet:reclaim-expired-gifts')
            ->daily()
            ->withoutOverlapping();

        // Allocate birthday gifts to customers whose birthday is today
        $schedule->command('wallet:allocate-birthday-gifts')
            ->daily()
            ->withoutOverlapping();

        // Access-expiry reminders (30 and 7 days); deduped per window.
        $schedule->command('enrollments:notify-expiring')
            ->dailyAt('09:00')
            ->withoutOverlapping();

        // Persist the expiry the panel already derives from the access window.
        $schedule->command('enrollments:expire-access')
            ->hourly()
            ->onOneServer()
            ->withoutOverlapping();
    })
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Public media on a stable, origin-independent path. No session or
            // API middleware: the storefront fetches these on every image miss.
            Route::get('/storage/{path}', App\Http\Controllers\PublicMediaController::class)
                ->where('path', '.*')
                ->name('public-media');

            Route::middleware('api')
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(function (): void {
                    require base_path('routes/Api/V1/api.php');

                    Route::middleware(['auth.cookie:staff', 'auth:staff', 'admin.audit'])
                        ->prefix('admin')
                        ->name('admin.')
                        ->group(function (): void {
                            require base_path('routes/Api/V1/admin/admin.php');
                        });

                    // The only group reachable without a guard, so it is the
                    // one that carries an abuse ceiling. The storefront server
                    // renders behind a single address and is given a higher
                    // bucket in the `shop-api` limiter.
                    Route::prefix('shop')
                        ->name('shop.')
                        ->middleware('throttle:shop-api')
                        ->group(function (): void {
                            require base_path('routes/Api/V1/shop/shop.php');
                        });
                });
        }
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies are configured in config/trustedproxy.php. They are
        // deliberately not passed to trustProxies() here: this callback runs as
        // soon as the HTTP kernel is resolved, before LoadConfiguration
        // bootstraps, so config() is not bound yet. The middleware itself reads
        // config('trustedproxy.proxies') when it handles a request.
        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            EnsureNumericRouteBindingsMiddleware::class,
            E2eResetGuard::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            '/webhooks/github-deployer',
        ]);
        // The settings saves that own a secret clear it with an explicit empty
        // string; converting it to null would make "clear" indistinguishable
        // from "keep the stored secret". Only those save requests need the raw
        // value; the provider data classes normalize every other empty input.
        $middleware->convertEmptyStringsToNull(except: [
            fn (Request $request): bool => $request->isMethod('put')
                && $request->is([
                    'api/v1/admin/settings/sms-gateways/*',
                    'api/v1/admin/settings/provisioning-providers/*',
                ]),
        ]);
        $middleware->redirectGuestsTo(function (Request $request): null {
            if ($request->is('api/*') || $request->is('admin/*') || $request->expectsJson()) {
                return null;
            }

            return null;
        });

        // Register custom middleware aliases
        $middleware->alias([
            'admin.audit'             => AdminAuditMiddleware::class,
            'profile.check'           => ProfileCheckMiddleware::class,
            'auth.cookie'             => AuthenticateTokenFromCookie::class,
            'throttle.password-login' => ThrottlePasswordLogin::class,
        ]);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, AuthenticateTokenFromCookie::class);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        $exceptions->dontReport([
            MellatException::class,
            App\Exceptions\Gateway\PaymentGatewayRejectedException::class,
        ]);
        $isApiRequest = function (Request $request): bool {
            return $request->expectsJson()
                || $request->is('api/*')
                || str_starts_with($request->path(), 'api/');
        };

        // 1. ValidationException (422 Unprocessable Entity)
        $exceptions->renderable(function (ValidationException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if (! $isApiRequest($request)) {
                return null;
            }

            return app(ShopPaymentOutcomeResponse::class)->validationFailure($request, $e)
                ?? apiResponse()->validationErrors($e->errors());
        });

        // 2. AuthenticationException (401 Unauthorized)
        $exceptions->renderable(function (AuthenticationException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                // Use your 'unauthorized' macro
                return apiResponse()->unauthorized(__('messages.unauthorized'), $e);
            }

            return null;
        });

        // 3. AccessDeniedHttpException (403 Forbidden)
        // (e.g., from Gate denials or Policies if user is authenticated but not authorized)
        $exceptions->renderable(function (AccessDeniedHttpException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->forbidden(__('messages.forbidden'), $e);
            }

            return null;
        });

        // 4. ModelNotFoundException (Typically leads to 404)
        $exceptions->renderable(function (ModelNotFoundException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->notFound(model: $e->getModel());
            }

            return null;
        });

        // 5. NotFoundHttpException (404 Not Found - for routes or other non-model 404s)
        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->notFound($e->getMessage());
            }

            return null;
        });

        // 6. MethodNotAllowedHttpException (405 Method Not Allowed)
        $exceptions->renderable(function (MethodNotAllowedHttpException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->methodNotAllowed($e->getMessage() ?: (string) __('messages.method_not_allowed'));
            }

            return null;
        });

        // 6.5. RefundValidationException (422 Unprocessable Entity)
        $exceptions->renderable(function (RefundValidationException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->error($e->getMessage(), 422);
            }

            return null;
        });

        // 6.6. RefundGatewayException (502 Bad Gateway — payment gateway failures)
        $exceptions->renderable(function (RefundGatewayException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->error($e->getMessage(), 502);
            }

            return null;
        });

        // 6.7. MellatException (502 Bad Gateway — bank gateway errors)
        $exceptions->renderable(function (MellatException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->error($e->getMessage(), 502);
            }

            return null;
        });

        // 6.8. CustomValidationException (422 Unprocessable Entity — service-layer validation failures)
        $exceptions->renderable(function (CustomValidationException $e, Request $request) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->validationError($e->getMessage());
            }

            return null;
        });

        // 7. Other generic HttpExceptions (e.g., 419 CSRF, 400 Bad Request not caught by others)
        $exceptions->renderable(function (
            Symfony\Component\HttpKernel\Exception\HttpException $e,
            Request $request
        ) use ($isApiRequest): ?ApiResponseInterface {
            if ($isApiRequest($request)) {
                return apiResponse()->error(
                    $e->getMessage(),
                    $e->getStatusCode(),
                    null,
                    $e->getHeaders()
                );
            }

            return null;
        });

        // 8. Generic Fallback for any other Throwable (defaults to 500 Internal Server Error)
        $exceptions->renderable(function (Throwable $e, Request $request) use ($isApiRequest) {
            $isLikelySafeToUseConfig = ! ($e instanceof ParseError); // Basic check
            $isDebug                 = false; // Default to not debug for safety

            if ($isLikelySafeToUseConfig && app()->bound('config')) {
                try {
                    $isDebug = config('app.debug', false);
                } catch (Throwable $configEx) {
                    // Config access failed, assume not debug mode for safety, or log this specific failure.
                    // error_log("Error handler: Failed to access config: " . $configEx->getMessage());
                    $isDebug = false; // Or true, if you prefer to default to verbose on config failure
                }
            } elseif ($e instanceof ParseError) {
                // For ParseError, if we even reach here, assume debug is desired for max info,
                // but we can't trust config().
                // The actual ParseError message will be the most valuable.
                $isDebug = true;
            }

            if ($isApiRequest($request)) {
                $responsePayload = [];
                $baseMessage     = (string) __('messages.server_error'); // Simplest fallback

                // Attempt to get a localized message only if config seems safe
                if ($isLikelySafeToUseConfig && app()->bound('config') && function_exists('__')) {
                    try {
                        $baseMessage = __('messages.server_error');
                    } catch (Throwable $localizationError) {
                        // Could log $localizationError if $isLikelySafeToUseConfig
                    }
                }

                $responsePayload['message'] = ($isDebug && ! ($e instanceof ParseError)) ? $e->getMessage() : $baseMessage;
                // For ParseError, $e->getMessage() IS the critical info.
                if ($e instanceof ParseError) {
                    $responsePayload['message'] = __('messages.parse_error').': '.$e->getMessage();
                }

                if ($isDebug) {
                    $responsePayload['debug'] = [
                        'exception_class' => get_class($e),
                        'message'         => $e->getMessage(), // Can be redundant with top-level message
                        'file'            => $e->getFile(),
                        'line'            => $e->getLine(),
                    ];
                    // For ParseError, trace might not be very useful or available.
                    // Only add trace if not a ParseError and isDebug.
                    if (! ($e instanceof ParseError)) {
                        try {
                            $traceString = $e->getTraceAsString();
                            json_encode($traceString); // Test encodability
                            if (json_last_error() === JSON_ERROR_NONE) {
                                $responsePayload['debug']['trace'] = $traceString;
                            } else {
                                $responsePayload['debug']['trace'] = 'Trace not encodable: '.json_last_error_msg();
                            }
                        } catch (Throwable $traceEx) {
                            $responsePayload['debug']['trace_error'] = 'Could not get trace: '.$traceEx->getMessage();
                        }
                    }
                }

                // Attempt to send JSON. If json_encode itself fails, this might still be empty.
                try {
                    return response()->json($responsePayload, 500);
                } catch (Throwable $jsonException) {
                    // VERY last resort if even building the JsonResponse fails.
                    // error_log("FATAL: Could not construct JSON response in error handler: " . $jsonException->getMessage());
                    // Return a plain text response as Symfony Response might be available
                    return new Symfony\Component\HttpFoundation\Response(
                        (string) __('messages.server_error_details',
                            ['class' => get_class($e)]
                        ),
                        500,
                        ['Content-Type' => 'text/plain']
                    );
                }
            }

            return null;
        });

        $exceptions->respond(function (
            Responsable|Symfony\Component\HttpFoundation\Response $response,
            Throwable $exception,
            Request $request,
        ): Responsable|Symfony\Component\HttpFoundation\Response {
            if (! in_array($request->route()?->getName(), [
                'api.v1.admin.imports.preview',
                'api.v1.admin.imports.approve',
                'api.v1.admin.exports.create',
                'api.v1.admin.exports.download',
            ], true)) {
                return $response;
            }

            $logger           = app(SpreadsheetAuditLogger::class);
            $context          = app(SpreadsheetAuditContext::class);
            $operation        = $logger->operationFor($request);
            $renderedResponse = $response instanceof Responsable ? $response->toResponse($request) : $response;

            if ($operation !== null && $context->operation() === $operation && $context->adminId() !== null) {
                $logger->record($request, $renderedResponse, $context);
            }

            return $renderedResponse;
        });

    })->create();
