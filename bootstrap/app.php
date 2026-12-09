<?php

use App\Http\Middleware\AuthenticateOperations;
use App\Http\Middleware\EnsureEmailVerifiedForSetup;
use App\Http\Middleware\EnsureSessionCurrent;
use App\Http\Middleware\SecurityResponseHeaders;
use App\Http\Middleware\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/terminal.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware(AuthenticateOperations::class)->group(base_path('routes/operations.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['session.current' => EnsureSessionCurrent::class, 'verified.setup' => EnsureEmailVerifiedForSetup::class]);
        $middleware->web(append: [SecurityResponseHeaders::class]);
        $middleware->replace(TrustProxies::class, TrustedProxies::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'code', 'recovery_code', 'token', 'secret']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
