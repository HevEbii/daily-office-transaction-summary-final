<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Week 14 (DR-10): refuses any request that did not arrive over HTTPS.
 * Behind the Apache TLS front, Laravel knows a request is secure from
 * X-Forwarded-Proto, which it trusts only from 127.0.0.1 (bootstrap/app.php).
 * DOTS_ALLOW_HTTP=true switches this off for local debugging only.
 */
class RequireHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->secure() && ! config('dots.allow_http')) {
            throw new ApiError(403, 'HTTPS_REQUIRED', 'This service accepts HTTPS only.');
        }

        return $next($request);
    }
}
