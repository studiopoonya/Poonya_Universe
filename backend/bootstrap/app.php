<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        // Auth is Bearer-token only (no cookie sessions), so Sanctum's stateful/CSRF
        // mode is deliberately off — it rejected same-domain POSTs with 419.

        // This is an API only (the site is a separate app): never redirect guests to a "login" page
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'admin'      => \App\Http\Middleware\EnsureIsAdmin::class,
            'admin.only' => \App\Http\Middleware\EnsureIsAdminOnly::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Real errors → activity log + an email to the admin (throttled); the normal log file still gets them
        $exceptions->report(fn (\Throwable $e) => \App\Services\ErrorMonitor::report($e));

        // Always answer in JSON (e.g. 401 instead of a 500 when a link to the API is opened in a browser)
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
    })->create();
