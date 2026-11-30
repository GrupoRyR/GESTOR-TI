<?php

use App\Http\Controllers\Api\ApiError;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustConfiguredProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First in the global stack = outermost: even a maintenance 503 or an error page gets the security headers.
        $middleware->prepend(SecurityHeaders::class);

        // Proxy trust comes from TRUSTED_PROXIES (empty = nobody), read per request.
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The Panel API answers every error in one shape (docs/panel-api.md); the web keeps Laravel's own.
        $exceptions->render(fn (ValidationException $e, Request $request) => $request->is('api/*')
            ? ApiError::response(422, 'validation_failed', 'The request is not valid.', $e->errors())
            : null);
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => $request->is('api/*')
            ? ApiError::response(404, 'not_found', 'Not found.')
            : null);
        $exceptions->render(fn (MethodNotAllowedHttpException $e, Request $request) => $request->is('api/*')
            ? ApiError::response(405, 'method_not_allowed', 'Method not allowed.', null, ['Allow' => (string) ($e->getHeaders()['Allow'] ?? '')])
            : null);
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->is('api/*')
            ? ApiError::response(429, 'too_many_requests', 'Too many requests. Try again later.', null, array_map('strval', $e->getHeaders()))
            : null);
    })->create();
