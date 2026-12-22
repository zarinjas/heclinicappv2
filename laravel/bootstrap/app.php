<?php

use App\Http\Middleware\McpAuth;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['oauth/register']);
        $middleware->web(append: [\App\Http\Middleware\McpOAuthAdmin::class]);
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'mcp.auth' => McpAuth::class,
        ]);

        // Redirect unauthenticated web (admin panel) users to the admin login,
        // otherwise Laravel tries `route('login')` which doesn't exist → 500.
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
