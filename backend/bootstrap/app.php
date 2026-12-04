<?php

use App\Http\Middleware\BodyLimits;
use App\Http\Middleware\DevToolsEnabled;
use App\Http\Middleware\RequestContext;
use App\Http\Middleware\RequireHttps;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\Surface;
use App\Support\ApiError;
use App\Support\StructuredLog;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One error envelope for every API error: {"error": {"code", "message", "details"}}. */
$envelope = function (int $status, string $code, string $message, ?array $details = null) {
    $error = ['code' => $code, 'message' => $message];
    if ($details !== null) {
        $error['details'] = $details;
    }
    $response = response()->json(['error' => $error], $status);
    if (StructuredLog::$requestId) {
        $response->headers->set('X-Request-Id', StructuredLog::$requestId);
    }

    return $response;
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Week 14: the summary receiver's routes (served by the receiver process only).
            Route::middleware('api')->prefix('receiver')->group(base_path('routes/receiver.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Week 15 (HL-05): global, so every answer gets the security headers and a request ID,
        // including the CORS preflight and a 405 raised while routing. The body checks (400/413) are
        // in BodyLimits, inside the API group, so their answers also carry HSTS.
        $middleware->prepend([SecurityHeaders::class, RequestContext::class]);
        $middleware->api(prepend: [BodyLimits::class, RequireHttps::class]);
        $middleware->alias([
            'role' => RequireRole::class,
            'devtools' => DevToolsEnabled::class,
            'surface' => Surface::class,
        ]);
        // Week 14 (DR-10): only the local Apache TLS front may say a request was HTTPS.
        // Week 16 (R-13): which addresses count as that front now comes from config/trustedproxy.php
        // (DOTS_TRUSTED_PROXIES), read per request; the production-like server trusts none.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($envelope): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Expected errors are part of the API contract, not application errors.
        $exceptions->dontReport([ApiError::class]);

        $exceptions->render(fn (ApiError $e) => $envelope($e->status, $e->errorCode, $e->getMessage(), $e->details));

        $exceptions->render(fn (ValidationException $e) => $envelope(422, 'VALIDATION_FAILED', 'Some fields are invalid.',
            ['fields' => array_map(fn ($m) => $m[0], $e->errors())]));

        $exceptions->render(fn (ModelNotFoundException|NotFoundHttpException $e, Request $r) => $r->is('api/*')
            ? $envelope(404, 'NOT_FOUND', 'Not found.') : null);

        $exceptions->render(fn (MethodNotAllowedHttpException $e, Request $r) => $r->is('api/*')
            ? $envelope(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.') : null);

        $exceptions->render(function (Throwable $e, Request $r) use ($envelope) {
            if (! $r->is('api/*') || $e instanceof HttpExceptionInterface) {
                return null;
            }
            // Week 18 (TC18-30): the database cannot be reached (MySQL stopped or restarting). Nothing is wrong with
            // the program, so this is a temporary 503 the client may retry, not an "unexpected server error".
            // Laravel's own detector decides; any other database error is still a 500 below.
            if ($e instanceof QueryException && app(LostConnectionDetector::class)->causedByLostConnection($e->getPrevious() ?? $e)) {
                StructuredLog::warn('http.database_unavailable', 'The database could not be reached', ['exception' => $e::class]);

                return $envelope(503, 'DATABASE_UNAVAILABLE', 'The office database is not available right now. Nothing was saved. '
                    .'Try again in a minute; if this continues, tell the operator. Reference: '.(StructuredLog::$requestId ?? 'n/a'))
                    ->header('Retry-After', '30');
            }
            // Unexpected error: details stay in the protected logs, the client gets a reference.
            StructuredLog::error('http.unhandled', mb_substr($e->getMessage(), 0, 300), ['exception' => $e::class]);

            return $envelope(500, 'INTERNAL', 'Unexpected server error. Reference: '.(StructuredLog::$requestId ?? 'n/a'));
        });
    })->create();
