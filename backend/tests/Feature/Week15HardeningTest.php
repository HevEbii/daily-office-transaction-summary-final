<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Models\AuditLog;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Week 15 (IA6) feature tests. Names carry the IDs in docs/week15/TRACEABILITY_MATRIX.md.
 * Each test asserts the correct behaviour (the requirement). The matrix predicted
 * which ones fail on the Week 14 code; actual results are in docs/week15/TEST_RECORD.md.
 */
class Week15HardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['dots.dev_tools' => true]);
    }

    public function test_ut01_a_refused_fault_request_changes_no_stage(): void
    {
        $r = $this->as('admin')->putJson('/api/dev/faults', ['aggregation' => 'permanent', 'delivery' => 'bogus']);
        $modes = $this->as('admin')->getJson('/api/dev/faults')->json('modes');

        // Both checks in one assertion, so a failure shows the status and the state.
        $this->assertSame(['status' => 422, 'modes' => ['aggregation' => 'none', 'delivery' => 'none']],
            ['status' => $r->status(), 'modes' => $modes]);
    }

    public function test_ut02_log_query_parameters_are_validated(): void
    {
        $got = [];
        foreach (['limit=-1', 'limit=abc', 'level=bogus'] as $q) {
            $got[$q] = $this->as('supervisor')->getJson("/api/logs?{$q}")->status();
        }
        $this->assertSame(['limit=-1' => 422, 'limit=abc' => 422, 'level=bogus' => 422], $got);
    }

    public function test_ut03_review_item_status_and_job_date_filters_are_validated(): void
    {
        $got = [
            'review-items?status=bogus' => $this->as('supervisor')->getJson('/api/review-items?status=bogus')->status(),
            'jobs?date=not-a-date' => $this->as('supervisor')->getJson('/api/jobs?date=not-a-date')->status(),
        ];
        $this->assertSame(['review-items?status=bogus' => 422, 'jobs?date=not-a-date' => 422], $got);
    }

    public function test_ut04_failure_reason_is_3_to_120_characters_on_capture_and_on_status_change(): void
    {
        $capture = fn (string $ref, string $reason) => $this->as('staff')->postJson('/api/transactions',
            ['reference' => $ref, 'type' => 'inquiry', 'status' => 'failed', 'failureReason' => $reason])->status();
        $pending = fn (string $ref) => $this->as('staff')->postJson('/api/transactions', ['reference' => $ref, 'type' => 'inquiry'])->json('id');
        $change = fn (string $id, string $reason) => $this->as('staff')->patchJson("/api/transactions/{$id}/status",
            ['status' => 'failed', 'failureReason' => $reason])->status();

        $got = [
            'capture 2 chars' => $capture('W15-UT04-A', 'ab'),
            'capture 121 chars' => $capture('W15-UT04-B', str_repeat('r', 121)),
            'capture 120 chars' => $capture('W15-UT04-C', str_repeat('r', 120)),
            'status 2 chars' => $change($pending('W15-UT04-D'), 'ab'),
            'status 121 chars' => $change($pending('W15-UT04-E'), str_repeat('r', 121)),
            'status 3 chars' => $change($pending('W15-UT04-F'), 'abc'),
        ];
        $this->assertSame(['capture 2 chars' => 422, 'capture 121 chars' => 422, 'capture 120 chars' => 201,
            'status 2 chars' => 422, 'status 121 chars' => 422, 'status 3 chars' => 200], $got);
    }

    public function test_ut05_a_database_failure_during_capture_stores_nothing(): void
    {
        $transactions = Transaction::count();
        $audit = AuditLog::count();
        // The audit row is written inside the same transaction as the capture. Make it fail.
        AuditLog::creating(function () {
            throw new \RuntimeException('UT-05: audit insert refused');
        });

        $r = $this->as('staff')->postJson('/api/transactions', ['reference' => 'W15-UT05-0001', 'type' => 'inquiry']);

        $r->assertStatus(500)->assertJsonPath('error.code', 'INTERNAL');
        $this->assertStringNotContainsString('UT-05', $r->getContent(), 'no internal detail in the answer');
        $this->assertSame([$transactions, $audit], [Transaction::count(), AuditLog::count()], 'nothing half-stored');
    }

    public function test_ut06_error_answers_and_the_cors_preflight_carry_the_security_headers(): void
    {
        $token = $this->as('staff');
        $answers = [
            '400 bad JSON' => $this->call('POST', '/api/transactions', [], [], [], $this->jsonServer(), '{oops'),
            '413 too large' => $this->call('POST', '/api/transactions', [], [], [], $this->jsonServer(), str_repeat(' ', 16 * 1024 + 1)),
            '405 wrong method' => $this->as('staff')->deleteJson('/api/transactions'),
            'preflight' => $this->call('OPTIONS', '/api/transactions', [], [], [], [
                'HTTP_ORIGIN' => 'http://localhost:5000', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PATCH',
            ]),
        ];
        $got = [];
        foreach ($answers as $name => $r) {
            $got[$name] = [
                'status' => $r->getStatusCode(),
                'nosniff' => $r->headers->get('X-Content-Type-Options') === 'nosniff',
                'no-store' => str_contains((string) $r->headers->get('Cache-Control'), 'no-store'),
            ];
        }
        $this->assertSame([
            '400 bad JSON' => ['status' => 400, 'nosniff' => true, 'no-store' => true],
            '413 too large' => ['status' => 413, 'nosniff' => true, 'no-store' => true],
            '405 wrong method' => ['status' => 405, 'nosniff' => true, 'no-store' => true],
            'preflight' => ['status' => 204, 'nosniff' => true, 'no-store' => true],
        ], $got);
    }

    public function test_ut07_an_unknown_username_costs_the_same_hashing_as_a_known_one(): void
    {
        User::create(['username' => 'ut07.known', 'display_name' => 'UT-07', 'role' => 'staff', 'password' => 'right-password-07']);
        $counter = new CountingHasher(app('hash'));

        $count = function (string $username) use ($counter): int {
            // Each real request starts PHP afresh, so nothing cached in a static survives.
            $decoy = new \ReflectionProperty(AuthController::class, 'decoy');
            $decoy->setValue(null, null);
            Hash::swap($counter);
            $counter->calls = 0;
            $this->postJson('/api/auth/login', ['username' => $username, 'password' => 'wrong-password-07'])->assertStatus(401);
            Hash::swap($counter->inner);

            return $counter->calls;
        };

        // The decoy is made once and kept in the cache (HL-01), so the first unknown-username
        // sign-in after a cache clear still costs two; the requirement is the steady state.
        // (Warm-up added after the first run, which counted before any decoy existed.)
        $count('ut07.warmup');
        $this->assertSame(['known' => 1, 'unknown' => 1], ['known' => $count('ut07.known'), 'unknown' => $count('ut07.nobody')]);
    }

    public function test_ut08_a_lock_survives_200_failed_sign_ins_with_other_usernames(): void
    {
        User::create(['username' => 'ut08.locked', 'display_name' => 'UT-08', 'role' => 'staff', 'password' => 'right-password-08']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['username' => 'ut08.locked', 'password' => 'wrong'])->assertStatus(401);
        }
        for ($i = 0; $i < 200; $i++) {
            $this->postJson('/api/auth/login', ['username' => "flood{$i}", 'password' => 'wrong']);
        }

        $this->postJson('/api/auth/login', ['username' => 'ut08.locked', 'password' => 'right-password-08'])
            ->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
    }

    public function test_ut09_amounts_that_are_not_finite_numbers_are_refused(): void
    {
        $got = [];
        foreach (['NaN', 'Infinity', '1e400'] as $i => $amount) {
            $got[$amount] = $this->as('staff')->call('POST', '/api/transactions', [], [], [], $this->jsonServer(),
                '{"reference":"W15-UT09-'.$i.'","type":"refund","amount":"'.$amount.'"}')->status();
        }
        $this->assertSame(['NaN' => 422, 'Infinity' => 422, '1e400' => 422], $got);
    }

    public function test_ut10_unsafe_or_unreadable_settings_are_listed_without_their_values(): void
    {
        $weak = [
            'APP_ENV' => 'local', 'DOTS_SESSION_MINUTES' => '1440', 'DOTS_LOGIN_MAX_FAILURES' => '1000',
            'DOTS_LOGIN_LOCKOUT_MINUTES' => '0', 'DOTS_MAX_ATTEMPTS' => 'lots', 'DOTS_ALLOWED_ORIGINS' => '*,http://localhost:5000/app',
            'DOTS_DEV_TOOLS' => 'yes', 'DOTS_ENVELOPE_TTL_SECONDS' => 'secret-looking-value-123', 'ARGON_MEMORY' => '1024',
        ];
        $p = implode("\n", \App\Support\ConfigCheck::problems(fn ($k) => $weak[$k] ?? null));

        foreach (['DOTS_SESSION_MINUTES', 'DOTS_LOGIN_MAX_FAILURES', 'DOTS_LOGIN_LOCKOUT_MINUTES', 'DOTS_MAX_ATTEMPTS',
            'DOTS_ALLOWED_ORIGINS', 'DOTS_DEV_TOOLS', 'DOTS_ENVELOPE_TTL_SECONDS', 'ARGON_MEMORY'] as $key) {
            $this->assertStringContainsString($key, $p);
        }
        $this->assertStringNotContainsString('secret-looking-value-123', $p, 'values are never printed');
        $this->assertSame([], \App\Support\ConfigCheck::problems(fn ($k) => null), 'the defaults are safe');
    }

    public function test_ut11_env_example_passes_the_start_up_checks(): void
    {
        $example = [];
        foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m)) {
                $example[$m[1]] = trim($m[2], '"');
            }
        }
        $this->assertSame([], \App\Support\ConfigCheck::problems(fn ($k) => $example[$k] ?? null));
    }

    /** Server variables for a raw JSON request with the current test token. */
    private function jsonServer(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $this->transformHeadersToServerVars($this->defaultHeaders);
    }
}

/** Counts the expensive password-hash operations, passing everything through. */
class CountingHasher implements Hasher
{
    public int $calls = 0;

    public function __construct(public $inner) {}

    public function info($hashedValue)
    {
        return $this->inner->info($hashedValue);
    }

    public function make($value, array $options = [])
    {
        $this->calls++;

        return $this->inner->make($value, $options);
    }

    public function check($value, $hashedValue, array $options = [])
    {
        $this->calls++;

        return $this->inner->check($value, $hashedValue, $options);
    }

    public function needsRehash($hashedValue, array $options = [])
    {
        return $this->inner->needsRehash($hashedValue, $options);
    }

    public function __call($method, $args)
    {
        return $this->inner->{$method}(...$args);
    }
}
