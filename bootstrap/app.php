<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => Route::middleware('web')->group(base_path('routes/board.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel Cloud terminates TLS and forwards the client address. Omit
        // X-Forwarded-Prefix: this app is not mounted under a path prefix, and a
        // crafted prefix can rewrite generated password-reset links.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB);
        $middleware->redirectGuestsTo(fn (Request $request): string => route('board.login'));
        $middleware->redirectUsersTo(fn (Request $request): string => route('board.home'));
        $middleware->authenticateSessions();
        $middleware->alias([
            'auth.session' => \App\Http\Middleware\AuthenticateBoardSession::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
    })
    ->withExceptions(fn (Exceptions $exceptions) => $exceptions->shouldRenderJsonWhen(
        fn (Request $request) => $request->is('api/*') || $request->expectsJson()
    ))->create();
