<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ConfigCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Week 16 feature tests for release B: the per-client sign-in limit (R-15), trusted proxies from the
 * configuration (R-13), the background-worker signal and the production start-up checks.
 * IDs UT16-01 to UT16-08 match docs/week16/TEST_RECORD.md.
 */
class Week16DeploymentTest extends TestCase
{
    private function login(string $username, string $password, string $address = '127.0.0.1', array $headers = []): int
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address])->withHeaders($headers)
            ->postJson('/api/auth/login', ['username' => $username, 'password' => $password])->status();
    }

    public function test_ut16_01_guesses_across_many_usernames_from_one_client_are_refused_after_the_limit(): void
    {
        User::create(['username' => 'ut16.real', 'display_name' => 'UT16', 'role' => 'staff', 'password' => 'right-password-16']);
        $statuses = [];
        for ($i = 0; $i < 30; $i++) {
            $statuses[] = $this->login("guess{$i}", 'wrong', '10.0.0.5');
        }

        $this->assertSame(array_fill(0, 30, 401), $statuses);
        // The 31st attempt is refused before any password is checked, even a correct one from that address...
        $this->assertSame(429, $this->login('ut16.real', 'right-password-16', '10.0.0.5'));
        // ...while another address is not affected.
        $this->assertSame(200, $this->login('ut16.real', 'right-password-16', '10.0.0.6'));
    }

    public function test_ut16_02_a_successful_sign_in_does_not_reset_the_client_count(): void
    {
        User::create(['username' => 'ut16.own', 'display_name' => 'UT16', 'role' => 'staff', 'password' => 'right-password-16']);
        for ($i = 0; $i < 29; $i++) {
            $this->login("guess{$i}", 'wrong', '10.0.0.7');
        }
        $this->assertSame(200, $this->login('ut16.own', 'right-password-16', '10.0.0.7'));
        $this->assertSame(401, $this->login('guess-last', 'wrong', '10.0.0.7'));

        $this->assertSame(429, $this->login('guess-after', 'wrong', '10.0.0.7'));
    }

    public function test_ut16_03_the_per_user_lock_still_applies_from_any_address(): void
    {
        User::create(['username' => 'ut16.locked', 'display_name' => 'UT16', 'role' => 'staff', 'password' => 'right-password-16']);
        for ($i = 0; $i < 5; $i++) {
            $this->login('ut16.locked', 'wrong', '10.0.1.1');
        }

        $this->assertSame(429, $this->login('ut16.locked', 'right-password-16', '10.0.1.2'));
    }

    public function test_ut16_04_with_no_trusted_proxy_a_forged_forwarded_address_does_not_escape_the_limit(): void
    {
        config(['trustedproxy.proxies' => []]);
        $statuses = [];
        for ($i = 0; $i < 31; $i++) {
            $statuses[] = $this->login("guess{$i}", 'wrong', '127.0.0.1', ['X-Forwarded-For' => "10.9.0.{$i}"]);
        }

        $this->assertSame(array_merge(array_fill(0, 30, 401), [429]), $statuses);
    }

    public function test_ut16_05_trusting_127_0_0_1_lets_a_local_client_forge_its_address(): void
    {
        // The misconfiguration the production-like server must avoid (DOTS_TRUSTED_PROXIES=127.0.0.1
        // when PHP runs inside Apache and every local client is 127.0.0.1). Kept as a test so the
        // reason for the production setting stays visible.
        config(['trustedproxy.proxies' => ['127.0.0.1']]);
        $statuses = [];
        for ($i = 0; $i < 40; $i++) {
            $statuses[] = $this->login("guess{$i}", 'wrong', '127.0.0.1', ['X-Forwarded-For' => "10.9.1.{$i}"]);
        }

        $this->assertSame(array_fill(0, 40, 401), $statuses);
    }

    public function test_ut16_06_workers_signal_is_ok_with_a_recent_tick_and_no_waiting_job_and_shows_no_counts(): void
    {
        Cache::forever('dots:last_tick_at', now()->toIso8601String());

        $r = $this->getJson('/api/health/workers');

        $r->assertStatus(200)->assertJson(['status' => 'ok', 'queue' => 'ok', 'scheduler' => 'ok']);
        $this->assertSame(['status', 'queue', 'scheduler', 'time'], array_keys($r->json()));
    }

    public function test_ut16_07_workers_signal_reports_a_stalled_queue_and_a_stopped_scheduler(): void
    {
        Cache::forever('dots:last_tick_at', now()->subMinutes(5)->toIso8601String());
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subSeconds(120)->getTimestamp(), 'created_at' => now()->subSeconds(120)->getTimestamp()]);

        $this->getJson('/api/health/workers')->assertStatus(503)
            ->assertJson(['status' => 'degraded', 'queue' => 'stalled', 'scheduler' => 'stalled']);
    }

    public function test_ut16_08_production_settings_refuse_dev_tools_plain_http_and_trusting_everyone(): void
    {
        $unsafe = ['APP_ENV' => 'production', 'DOTS_DEV_TOOLS' => 'true', 'DOTS_ALLOW_HTTP' => 'true',
            'DOTS_TRUSTED_PROXIES' => '*', 'DOTS_LOGIN_MAX_FAILURES_PER_CLIENT' => '5'];
        $p = implode("\n", ConfigCheck::problems(fn ($k) => $unsafe[$k] ?? null));

        foreach (['DOTS_DEV_TOOLS', 'DOTS_ALLOW_HTTP', 'DOTS_TRUSTED_PROXIES', 'DOTS_LOGIN_MAX_FAILURES_PER_CLIENT'] as $key) {
            $this->assertStringContainsString($key, $p);
        }
        $safe = ['APP_ENV' => 'production', 'DOTS_DEV_TOOLS' => 'false', 'DOTS_ALLOW_HTTP' => 'false', 'DOTS_TRUSTED_PROXIES' => ''];
        $this->assertSame([], ConfigCheck::problems(fn ($k) => $safe[$k] ?? null), 'the production-like settings pass');
    }
}
