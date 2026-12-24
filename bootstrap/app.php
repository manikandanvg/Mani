<?php

use App\Http\Middleware\DeviceApiResponse;
use App\Http\Middleware\LogApiActivity;
use App\Http\Middleware\SetApiLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Razorpay posts webhooks without a CSRF token; authenticity is verified by HMAC signature.
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        // L-BOX device API: JSON + explicit Content-Length on every reply, errors included
        // (global so it also wraps the 401 / 422 the router renders). No-op off api/device/*.
        $middleware->append(DeviceApiResponse::class);
        // Mobile app language: X-Locale header → app locale for every API response.
        $middleware->api(append: [SetApiLocale::class, LogApiActivity::class]);
        // Minimum app version (board 2026-12-03): an app older than Head Office allows is signed
        // out and told to update. Off until a minimum is set in admin → Mobile Registry.
        $middleware->api(prepend: [\App\Http\Middleware\EnforceMinAppVersion::class]);
        // Expo desk staff ("expo_user") open nothing under /admin but the Expo desks and their PDFs.
        $middleware->web(append: [\App\Http\Middleware\RestrictExpoUser::class]);
        // Guests hitting an auth-guarded admin route (receipt / PDF streams) go to the
        // panel login — there is no plain "login" route, so the default would throw.
        $middleware->redirectGuestsTo(fn () => route('filament.admin.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // L-BOX boxes on 4G send no Accept header (the SIM7600 makes the request itself);
        // errors on the device API must still be JSON, never a redirect to the login page.
        $exceptions->shouldRenderJsonWhen(fn ($request, Throwable $e) => $request->is('api/device/*') || $request->expectsJson());
    })->create();
