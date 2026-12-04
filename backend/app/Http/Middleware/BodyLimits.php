<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects oversized or malformed JSON bodies before any controller runs (Week 13–14 rule,
 * moved out of RequestContext in Week 15, HL-05). It runs in the API group, inside the
 * global SecurityHeaders and after TrustProxies, so its 400 and 413 answers carry the same
 * headers, HSTS included, as every other answer. Bodies over 16 KiB are normally refused
 * earlier by the Apache front (HL-02); this is the second line.
 */
class BodyLimits
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = $request->getContent();
        // Week 16 (ISSUE-W16-007): the receiver's inbox has its own, larger limit for a day's summary.
        $limit = $request->is('receiver/*') ? config('dots.receiver_max_body_bytes') : config('dots.max_body_bytes');
        if (strlen($raw) > $limit) {
            throw new ApiError(413, 'PAYLOAD_TOO_LARGE', 'Body is too large.');
        }
        if (trim($raw) !== '' && in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
                throw new ApiError(400, 'BAD_REQUEST', 'Body must be a JSON object.');
            }
        }

        return $next($request);
    }
}
