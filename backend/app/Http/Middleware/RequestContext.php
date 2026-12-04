<?php

namespace App\Http\Middleware;

use App\Support\Ids;
use App\Support\StructuredLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-request correlation ID, body checks, and one structured log line per
 * API request. The ID is returned in the X-Request-Id header and appears in
 * every log entry for the request.
 */
class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) $request->headers->get('X-Request-Id', '');
        if (! preg_match('/^[A-Za-z0-9\-]{6,40}$/', $id)) {
            $id = Ids::new('REQ');
        }
        StructuredLog::$requestId = $id;
        $started = microtime(true);

        // Week 15 (HL-05): the body checks moved to BodyLimits (API group). This middleware is
        // now global and runs before TrustProxies, so an error raised here would not yet know
        // the request came over HTTPS (no HSTS on the answer).
        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        if ($request->method() !== 'OPTIONS' && ! $request->is('api/logs')) {
            StructuredLog::info('http.request', $request->method().' /'.$request->path(), [
                'method' => $request->method(),
                'path' => '/'.$request->path(),
                'status' => $response->getStatusCode(),
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'role' => $request->attributes->get('actor')?->role,
            ]);
        }

        return $response;
    }
}
