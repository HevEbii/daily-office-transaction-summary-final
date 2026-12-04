<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Hides the demo endpoints (/api/dev/*) completely when DOTS_DEV_TOOLS=false. */
class DevToolsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('dots.dev_tools')) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }

        return $next($request);
    }
}
