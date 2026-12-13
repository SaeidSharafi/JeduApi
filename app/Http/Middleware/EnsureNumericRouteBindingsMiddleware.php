<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects a non-numeric route parameter before the implicit binding query runs.
 *
 * Postgres refuses a text value compared against a bigint column (SQLSTATE
 * 22P02), which surfaced as an unhandled 500 and a Sentry event for what is
 * really a missing resource: `PUT /api/v1/shop/cart/items/abc`. Scanners fuzz
 * every public id, so the check covers the whole api group rather than the
 * admin panel alone.
 *
 * Routes that bind a custom field (`{product:slug}`, `{payment:uuid}`) or a
 * string-keyed model carry values that are never numeric and are left alone.
 */
final class EnsureNumericRouteBindingsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $route || ! $request->is('api/*')) {
            return $next($request);
        }

        foreach ($route->signatureParameters(['subClass' => Model::class]) as $parameter) {
            $value = $route->parameter($parameter->getName());

            // The binding has already been substituted (a model, null), or the
            // value is a usable integer: nothing to reject.
            if (! is_string($value) || is_numeric($value)) {
                continue;
            }

            $modelClass = $parameter->getType()?->getName();

            if ($modelClass === null || ! is_subclass_of($modelClass, Model::class)) {
                continue;
            }

            $model = new $modelClass;

            // The route's own binding field wins: only a primary-key binding is
            // guaranteed to be an integer.
            $bindingField = $route->bindingFields()[$parameter->getName()] ?? $model->getKeyName();

            if ($bindingField === $model->getKeyName() && $model->getKeyType() === 'int') {
                abort(404);
            }
        }

        return $next($request);
    }
}
