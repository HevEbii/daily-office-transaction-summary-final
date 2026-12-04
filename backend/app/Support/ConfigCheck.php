<?php

namespace App\Support;

/**
 * Week 15 (HL-11, Activity 2): refuse unsafe or unreadable settings at start-up.
 *
 * config/dots.php casts with (int), so "abc" silently became 0 and a 24-hour session or a
 * 1,000-failure sign-in limit started without a word. This check reads the raw environment
 * values and lists every problem at once. Messages name the setting and its allowed range,
 * never the value, so a secret pasted into the wrong line is not printed.
 */
final class ConfigCheck
{
    /** @var array<string, array{0:int,1:int}> whole-number settings and their allowed ranges */
    private const RANGES = [
        'DOTS_SESSION_MINUTES' => [1, 480],
        'DOTS_LOGIN_MAX_FAILURES' => [3, 10],
        'DOTS_LOGIN_LOCKOUT_MINUTES' => [5, 1440],
        'DOTS_MAX_ATTEMPTS' => [1, 10],
        'DOTS_BASE_BACKOFF_SECONDS' => [1, 60],
        'DOTS_MAX_BACKOFF_SECONDS' => [1, 3600],
        'DOTS_TICK_SECONDS' => [1, 3600],
        'DOTS_CATCH_UP_DAYS' => [0, 31],
        'DOTS_STALE_RUN_MINUTES' => [1, 1440],
        'DOTS_ENVELOPE_TTL_SECONDS' => [30, 3600],
        // Week 16
        'DOTS_LOGIN_MAX_FAILURES_PER_CLIENT' => [10, 500],
        'DOTS_LOGIN_CLIENT_WINDOW_MINUTES' => [1, 1440],
        'DOTS_WORKERS_QUEUE_MAX_AGE_SECONDS' => [10, 3600],
        'DOTS_WORKERS_SCHEDULER_MAX_AGE_SECONDS' => [30, 7200],
        'DOTS_RECEIVER_MAX_BODY_BYTES' => [16384, 1048576],
    ];

    private const SWITCHES = ['DOTS_DEV_TOOLS', 'DOTS_ALLOW_HTTP', 'DOTS_API_ENABLED', 'DOTS_RECEIVER_ENABLED', 'APP_DEBUG'];

    /**
     * @param  callable(string): mixed  $env  reads one raw environment value (null if unset)
     * @return list<string>
     */
    public static function problems(callable $env): array
    {
        $p = [];
        $int = function (string $key) use ($env, &$p): ?int {
            $raw = $env($key);
            if ($raw === null || $raw === '') {
                return null;
            }
            if (! preg_match('/^-?\d+$/', trim((string) $raw))) {
                $p[] = "{$key} could not be read as a whole number; fix or remove it.";

                return null;
            }

            return (int) $raw;
        };

        $values = [];
        foreach (self::RANGES as $key => [$lo, $hi]) {
            $v = $values[$key] = $int($key);
            if ($v !== null && ($v < $lo || $v > $hi)) {
                $p[] = "{$key} must be from {$lo} to {$hi}.";
            }
        }
        $base = $values['DOTS_BASE_BACKOFF_SECONDS'] ?? 2;
        $max = $values['DOTS_MAX_BACKOFF_SECONDS'] ?? 30;
        if ($max < $base) {
            $p[] = 'DOTS_MAX_BACKOFF_SECONDS must not be smaller than DOTS_BASE_BACKOFF_SECONDS.';
        }

        foreach (self::SWITCHES as $key) {
            $raw = $env($key);
            if ($raw !== null && ! is_bool($raw) && ! in_array(strtolower(trim((string) $raw)), ['true', 'false', '(true)', '(false)'], true)) {
                $p[] = "{$key} must be true or false.";
            }
        }

        $cutoff = $env('DOTS_CUTOFF');
        if ($cutoff !== null && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $cutoff))) {
            $p[] = 'DOTS_CUTOFF must be a time from 00:00 to 23:59.';
        }

        $origins = $env('DOTS_ALLOWED_ORIGINS');
        if ($origins !== null) {
            $usable = 0;
            foreach (array_filter(array_map('trim', explode(',', (string) $origins)), fn ($o) => $o !== '') as $o) {
                if (preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?$#', $o)) {
                    $usable++;
                } else {
                    $p[] = "DOTS_ALLOWED_ORIGINS entry \"{$o}\" is not allowed; list exact origins such as http://localhost:5000.";
                }
            }
            if ($usable === 0) {
                $p[] = 'DOTS_ALLOWED_ORIGINS lists no usable origin.';
            }
        }

        // Password hashing may be cheap only in the test suite (phpunit.xml sets low values).
        if ($env('APP_ENV') !== 'testing') {
            if (($env('HASH_DRIVER') ?? 'argon2id') !== 'argon2id') {
                $p[] = 'HASH_DRIVER must be argon2id.';
            }
            if ((int) ($env('ARGON_MEMORY') ?? 19456) < 19456 || (int) ($env('ARGON_TIME') ?? 2) < 2) {
                $p[] = 'ARGON_MEMORY must be at least 19456 and ARGON_TIME at least 2 (OWASP minimum).';
            }
        }
        if ($env('APP_ENV') === 'production' && filter_var($env('APP_DEBUG'), FILTER_VALIDATE_BOOL)) {
            $p[] = 'APP_DEBUG must be false when APP_ENV is production.';
        }

        // Week 16 (deployment): trusted proxies are exact addresses or ranges, never everyone.
        $proxies = $env('DOTS_TRUSTED_PROXIES');
        if ($proxies !== null) {
            foreach (array_filter(array_map('trim', explode(',', (string) $proxies)), fn ($x) => $x !== '') as $x) {
                if (! preg_match('#^[0-9a-fA-F:.]+(/\d{1,3})?$#', $x)) {
                    $p[] = 'DOTS_TRUSTED_PROXIES entries must be IP addresses or ranges such as 127.0.0.1 ("*" is not allowed).';
                    break;
                }
            }
        }
        // Week 16: a production configuration must not switch on the demo tools or plain HTTP.
        if ($env('APP_ENV') === 'production') {
            foreach (['DOTS_DEV_TOOLS', 'DOTS_ALLOW_HTTP'] as $key) {
                if (filter_var($env($key), FILTER_VALIDATE_BOOL)) {
                    $p[] = "{$key} must be false when APP_ENV is production.";
                }
            }
        }

        return $p;
    }
}
