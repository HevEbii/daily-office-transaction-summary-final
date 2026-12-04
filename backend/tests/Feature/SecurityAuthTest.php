<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Week 14 authentication, authorization, transport and logging tests.
 * Test names carry the IDs predicted in docs/week14/TEST_RECORD.md.
 */
class SecurityAuthTest extends TestCase
{
    private const STAFF_PW = 'correct-horse-staff-1';

    protected function setUp(): void
    {
        parent::setUp();
        User::create(['username' => 'ana.staff', 'display_name' => 'Ana Fictional', 'role' => 'staff', 'password' => self::STAFF_PW]);
        User::create(['username' => 'sam.admin', 'display_name' => 'Sam Fictional', 'role' => 'admin', 'password' => 'correct-horse-admin-1']);
    }

    private function login(string $username = 'ana.staff', string $password = self::STAFF_PW)
    {
        return $this->postJson('/api/auth/login', ['username' => $username, 'password' => $password]);
    }

    private function token(): string
    {
        return $this->login()->assertOk()->json('token');
    }

    public function test_s01_valid_sign_in_returns_token_expiry_and_role_from_the_account(): void
    {
        $this->login()->assertOk()
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonPath('user.username', 'ana.staff')
            ->assertJsonStructure(['token', 'expiresAt', 'user' => ['username', 'name', 'role']]);
    }

    public function test_s02_s03_wrong_password_and_unknown_username_are_identical(): void
    {
        $wrong = $this->login('ana.staff', 'not-the-password')->assertStatus(401)->json();
        $unknown = $this->login('nobody.here', 'not-the-password')->assertStatus(401)->json();
        $this->assertSame('INVALID_CREDENTIALS', $wrong['error']['code']);
        $this->assertSame($wrong, $unknown);
    }

    public function test_s04_no_token_is_refused(): void
    {
        $this->getJson('/api/dashboard')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_s05_a_token_with_one_character_changed_is_refused(): void
    {
        $t = $this->token();
        $last = substr($t, -1);
        $altered = substr($t, 0, -1).($last === 'A' ? 'B' : 'A');
        $this->withToken($altered)->getJson('/api/dashboard')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_s06_a_token_past_its_expiry_is_refused(): void
    {
        $t = $this->token();
        $this->withToken($t)->getJson('/api/dashboard')->assertOk();
        $this->at('2026-10-26 09:30');
        $this->withToken($t)->getJson('/api/dashboard')->assertStatus(401)->assertJsonPath('error.code', 'SESSION_EXPIRED');
    }

    public function test_s07_a_token_after_sign_out_is_refused(): void
    {
        $t = $this->token();
        $this->withToken($t)->postJson('/api/auth/logout')->assertOk();
        $this->withToken($t)->getJson('/api/dashboard')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_s08_a_forged_role_header_has_no_effect(): void
    {
        $t = $this->token();
        $this->withToken($t)->withHeaders(['X-Role' => 'admin', 'X-Actor' => 'Sam Fictional'])
            ->postJson('/api/summaries/2026-10-25/run', ['force' => true])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_s08b_the_audit_trail_names_the_verified_account_not_a_claimed_one(): void
    {
        $t = $this->token();
        $this->withToken($t)->withHeaders(['X-Actor' => 'Somebody Else', 'X-Role' => 'admin'])
            ->postJson('/api/transactions', ['reference' => 'OR-7001', 'type' => 'inquiry'])
            ->assertCreated()->assertJsonPath('capturedBy', 'Ana Fictional');
    }

    public function test_s09_staff_cannot_acknowledge_a_summary(): void
    {
        $this->withToken($this->token())->postJson('/api/summaries/2026-10-25/acknowledge')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_s10_the_sixth_attempt_is_refused_even_with_the_correct_password(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('ana.staff', 'wrong-wrong-wrong')->assertStatus(401);
        }
        $r = $this->login()->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
        $this->assertArrayNotHasKey('token', $r->json());

        // The lock ends by itself after 15 minutes.
        $this->at('2026-10-26 09:16');
        $this->login()->assertOk();
    }

    public function test_s11_an_origin_not_on_the_list_gets_no_cors_approval(): void
    {
        // With exactly one allowed origin, Laravel's CORS library always names
        // that origin. A browser at another origin compares and blocks; the
        // header never names the asking origin and is never "*".
        $r = $this->withHeaders(['Origin' => 'https://evil.example'])->getJson('/api/health');
        $this->assertNotSame('https://evil.example', $r->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $r->headers->get('Access-Control-Allow-Origin'));
        $this->withHeaders(['Origin' => 'http://localhost:5000'])->getJson('/api/health')
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5000');
    }

    public function test_s12_stored_hashes_are_argon2id_hold_no_plaintext_and_equal_passwords_differ(): void
    {
        User::create(['username' => 'twin.one', 'display_name' => 'Twin One', 'role' => 'staff', 'password' => 'same-password-here']);
        User::create(['username' => 'twin.two', 'display_name' => 'Twin Two', 'role' => 'staff', 'password' => 'same-password-here']);
        $a = DB::table('users')->where('username', 'twin.one')->value('password');
        $b = DB::table('users')->where('username', 'twin.two')->value('password');
        $this->assertStringStartsWith('$argon2id$', $a);
        $this->assertStringNotContainsString('same-password-here', $a);
        $this->assertNotSame($a, $b);
    }

    public function test_s13_logs_hold_no_password_or_token(): void
    {
        $t = $this->token();
        $this->withToken($t)->getJson('/api/dashboard')->assertOk();
        $this->login('ana.staff', 'wrong-secret-value')->assertStatus(401);
        $this->withToken($t)->postJson('/api/auth/logout')->assertOk();
        $log = (string) @file_get_contents(config('dots.log_path'));
        $this->assertStringContainsString('auth.login_succeeded', $log);
        $this->assertStringNotContainsString(self::STAFF_PW, $log);
        $this->assertStringNotContainsString('wrong-secret-value', $log);
        $this->assertStringNotContainsString(explode('|', $t)[1], $log);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('token', explode('|', $t)[1])->count());
    }

    public function test_s14_a_malformed_sign_in_body_gets_a_clean_error(): void
    {
        $r = $this->call('POST', '/api/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"username": ');
        $r->assertStatus(400)->assertJsonPath('error.code', 'BAD_REQUEST');
        $this->assertStringNotContainsString('#0', $r->getContent());
        $this->postJson('/api/auth/login', ['username' => 5])->assertStatus(422);
    }

    public function test_s15_an_unsafe_request_id_is_replaced(): void
    {
        $r = $this->withHeaders(['X-Request-Id' => 'bad"id'.str_repeat('x', 500)])->getJson('/api/health');
        $this->assertStringStartsWith('REQ-', $r->headers->get('X-Request-Id'));
    }

    public function test_s16_disabling_an_account_ends_its_sessions_at_once(): void
    {
        $t = $this->token();
        $this->artisan('dots:user', ['action' => 'disable', 'username' => 'ana.staff'])->assertSuccessful();
        $this->withToken($t)->getJson('/api/dashboard')->assertStatus(401);
        $this->login()->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_s17_a_request_that_reaches_laravel_over_plain_http_is_refused(): void
    {
        URL::forceRootUrl('http://localhost');
        URL::forceScheme('http');
        $this->getJson('/api/health')->assertStatus(403)->assertJsonPath('error.code', 'HTTPS_REQUIRED');
        // Only the local TLS front may claim HTTPS; anyone else's X-Forwarded-Proto is ignored.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->getJson('/api/health')->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->getJson('/api/health')->assertOk();
    }

    public function test_security_headers_and_a_health_check_that_reveals_nothing_internal(): void
    {
        $r = $this->getJson('/api/health')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame(['status', 'time'], array_keys($r->json()));
    }

    public function test_s46_the_api_process_does_not_serve_the_receiver(): void
    {
        $this->postJson('/receiver/inbox', ['v' => 1])->assertStatus(404);
        config(['dots.api_enabled' => false]);
        $this->postJson('/api/auth/login', ['username' => 'ana.staff', 'password' => self::STAFF_PW])->assertStatus(404);
    }
}
