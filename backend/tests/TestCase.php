<?php

namespace Tests;

use App\Domain\SummaryScheduler;
use App\Models\User;
use App\Support\StructuredLog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Tests run against the MySQL test database (dots_week14_test, see .env.testing)
 * with the real database queue. Time is frozen with Carbon::setTestNow, so the
 * cutoff and the retry backoff are tested without waiting.
 *
 * Week 14: requests are made over HTTPS (the API refuses plain HTTP), and
 * as() signs in with a real Sanctum token instead of X-Role / X-Actor headers.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase {
        migrateFreshUsing as baseMigrateFreshUsing;
    }

    /** @var array<string, string> plain-text tokens of the accounts made by as() */
    private array $tokens = [];

    /** Week 14: the receiver's tables live in their own migration folder (DR-13). */
    protected function migrateFreshUsing(): array
    {
        return $this->baseMigrateFreshUsing() + ['--path' => ['database/migrations', 'database/migrations/receiver']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = [];
        // Requests go to https://localhost, as they would through the Apache TLS front.
        URL::forceRootUrl('https://localhost');
        URL::forceScheme('https');
        $log = storage_path('framework/testing/structured-test.log');
        @mkdir(dirname($log), 0777, true);
        @unlink($log);
        config(['dots.log_path' => $log, 'dots.cutoff' => '17:00', 'dots.max_attempts' => 3]);
        StructuredLog::$requestId = null;
        $this->at('2026-10-26 09:00');
        SummaryScheduler::setStartedAt(CarbonImmutable::parse('2026-10-26 08:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Freeze the clock at a local (APP_TIMEZONE) time. */
    protected function at(string $local): void
    {
        $t = Carbon::parse($local, config('app.timezone'));
        Carbon::setTestNow($t);
        CarbonImmutable::setTestNow($t->toImmutable());
    }

    /**
     * Week 14: acts as a real signed-in account with the given role. The
     * display name becomes the actor name, as before. Because tests move the
     * frozen clock by hours, a token that has expired meanwhile is replaced,
     * as a real user would sign in again.
     */
    protected function as(string $role, string $name = 'Tester'): static
    {
        $key = "{$role}|{$name}";
        $user = User::firstOrCreate(
            ['username' => strtolower($role.'.'.preg_replace('/[^a-z0-9]/i', '', $name))],
            ['display_name' => $name, 'role' => $role, 'password' => 'test-password-'.$role],
        );
        $current = isset($this->tokens[$key]) ? $user->tokens()->find((int) strtok($this->tokens[$key], '|')) : null;
        if (! $current || $current->expires_at->lte(now())) {
            $this->tokens[$key] = $user->createToken('test', ['*'], now()->addMinutes(30))->plainTextToken;
        }

        return $this->withToken($this->tokens[$key]);
    }

    /**
     * Run the queue worker until no job is left, jumping the clock forward to
     * each job's available_at (that is how backoff delays are "waited").
     */
    protected function drainQueue(int $max = 40): void
    {
        for ($i = 0; $i < $max; $i++) {
            $next = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
            if ($next === null) {
                return;
            }
            if ($next > now()->getTimestamp()) {
                $this->at(Carbon::createFromTimestamp($next, config('app.timezone'))->format('Y-m-d H:i:s'));
            }
            Artisan::call('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => 'default']);
        }
        $this->fail('The queue did not drain.');
    }

    /** @return array<int, array<string,mixed>> */
    protected function logEvents(string $event): array
    {
        return array_values(array_filter(StructuredLog::recent(500), fn ($e) => $e['event'] === $event));
    }
}
