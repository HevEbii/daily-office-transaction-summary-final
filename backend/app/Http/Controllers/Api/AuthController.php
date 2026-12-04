<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Support\ApiError;
use App\Support\StructuredLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Week 14 sign-in (DR-07, DR-08). Passwords are checked against Argon2id
 * hashes; tokens are Sanctum personal access tokens with an expiry.
 */
class AuthController extends Controller
{
    /** Hash checked for unknown usernames, so timing does not reveal which exist. */
    private static ?string $decoy = null;

    /**
     * Week 15 (HL-01): PHP starts every request afresh, so the static above was
     * empty each time and an unknown username cost a new hash plus a check (two
     * Argon2id runs) where a known one cost one. The decoy now lives in the cache.
     */
    private static function decoy(): string
    {
        return self::$decoy ??= Cache::rememberForever('auth:decoy-hash', fn () => Hash::make(Str::random(32)));
    }

    public function login(Request $r): JsonResponse
    {
        $body = json_decode(trim($r->getContent()) ?: '{}', true);
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;
        $fields = [];
        if (! is_string($username) || trim($username) === '' || mb_strlen($username) > 40) {
            $fields['username'] = 'Enter your username.';
        }
        if (! is_string($password) || $password === '' || mb_strlen($password) > 128) {
            $fields['password'] = 'Enter your password.';
        }
        if ($fields !== []) {
            throw ApiError::validation('Check the highlighted fields.', $fields);
        }

        $name = Str::lower(trim($username));
        $limiterKey = 'login:'.$name;
        // Week 16 (R-15): guesses spread over many usernames from one client address. The address
        // is the real one only if no untrusted proxy can rewrite it (config/trustedproxy.php).
        $clientKey = 'login-client:'.$r->ip();
        if (RateLimiter::tooManyAttempts($clientKey, (int) config('dots.login_max_failures_per_client'))) {
            StructuredLog::warn('auth.login_client_locked', 'Sign-in refused: too many failed sign-ins from this client');
            throw new ApiError(429, 'TOO_MANY_ATTEMPTS', 'Too many failed sign-ins from this device. Wait '
                .config('dots.login_client_window_minutes').' minutes, then try again.');
        }
        if (RateLimiter::tooManyAttempts($limiterKey, (int) config('dots.login_max_failures'))) {
            StructuredLog::warn('auth.login_locked', 'Sign-in refused while locked');
            throw new ApiError(429, 'TOO_MANY_ATTEMPTS', 'Too many failed attempts. Wait '.config('dots.login_lockout_minutes').' minutes, then try again.');
        }

        $user = User::where('username', $name)->first();
        $hash = $user?->password ?? self::decoy();
        $ok = Hash::check($password, $hash);

        if (! $ok || ! $user || $user->isDisabled()) {
            RateLimiter::hit($limiterKey, (int) config('dots.login_lockout_minutes') * 60);
            RateLimiter::hit($clientKey, (int) config('dots.login_client_window_minutes') * 60);
            StructuredLog::warn('auth.login_failed', 'Sign-in failed');

            throw new ApiError(401, 'INVALID_CREDENTIALS', 'Incorrect username or password.');
        }

        RateLimiter::clear($limiterKey);
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password])->save();   // re-hashed with current parameters
        }
        $expiresAt = now()->addMinutes((int) config('dots.session_minutes'));
        $token = $user->createToken('web', ['*'], $expiresAt);
        StructuredLog::info('auth.login_succeeded', 'Signed in', ['role' => $user->role]);

        return response()->json([
            'token' => $token->plainTextToken,
            'expiresAt' => $expiresAt->utc()->toIso8601String(),
            'user' => $user->toApi(),
        ]);
    }

    public function logout(Request $r): JsonResponse
    {
        $r->attributes->get('token')->delete();
        StructuredLog::info('auth.logout', 'Signed out', ['role' => $r->attributes->get('actor')->role]);

        return response()->json(['status' => 'signed_out']);
    }

    public function me(Request $r): JsonResponse
    {
        $token = $r->attributes->get('token');

        return response()->json($token->tokenable->toApi() + ['expiresAt' => $token->expires_at?->utc()->toIso8601String()]);
    }
}
