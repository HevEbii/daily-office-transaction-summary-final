<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Week 14 (DR-08): authenticates the bearer token and checks the role.
 * Usage: ->middleware('role') for any signed-in account,
 * ->middleware('role:supervisor,admin') to restrict.
 *
 * The caller comes only from the token's row in MySQL. Any X-Role or X-Actor
 * header a client sends is ignored.
 */
class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$allowed): Response
    {
        $plain = (string) $request->bearerToken();
        $token = $plain === '' ? null : PersonalAccessToken::findToken($plain);
        if (! $token || ! $token->tokenable instanceof User) {
            throw new ApiError(401, 'UNAUTHENTICATED', 'Sign in to continue.');
        }
        // At or after its expiry time the token is no longer valid (ISSUE-W14L-002).
        if ($token->expires_at !== null && $token->expires_at->lte(now())) {
            $token->delete();
            throw new ApiError(401, 'SESSION_EXPIRED', 'Your session has expired. Please sign in again.');
        }

        /** @var User $user */
        $user = $token->tokenable;
        if ($user->isDisabled()) {
            throw new ApiError(401, 'UNAUTHENTICATED', 'Sign in to continue.');
        }

        $actor = $user->actor();
        $request->attributes->set('actor', $actor);
        $request->attributes->set('token', $token);
        if ($allowed !== [] && ! in_array($actor->role, $allowed, true)) {
            throw new ApiError(403, 'FORBIDDEN', "The {$actor->role} role cannot perform this action.", ['allowedRoles' => $allowed]);
        }

        return $next($request);
    }
}
