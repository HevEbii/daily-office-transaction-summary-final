<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Week 14 (DR-13): one codebase, two processes. The API process serves only
 * /api, the receiver process (.env.receiver) only /receiver. Usage:
 * ->middleware('surface:api') or ->middleware('surface:receiver').
 */
class Surface
{
    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $enabled = $surface === 'receiver' ? config('dots.receiver_enabled') : config('dots.api_enabled');
        if (! $enabled) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }

        return $next($request);
    }
}
