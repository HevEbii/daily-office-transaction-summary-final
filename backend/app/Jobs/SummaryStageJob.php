<?php

namespace App\Jobs;

use App\Domain\PermanentFailure;
use App\Domain\SummaryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one stage ("aggregate" or "deliver") of a daily-summary run on the
 * database queue. Laravel's queue provides the retry policy:
 *  - $tries: at most DOTS_MAX_ATTEMPTS attempts per stage;
 *  - backoff(): exponential delays with jitter, capped;
 *  - a PermanentFailure calls fail() at once (no retry);
 *  - failed(): after the last attempt, the run goes to manual review.
 * If the worker process dies mid-attempt, the reserved job becomes available
 * again after retry_after and the next attempt resumes the run.
 */
class SummaryStageJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    /** @var array<int,int> backoff in seconds after attempt 1, 2, ... (fixed at dispatch so logs match) */
    public array $delays;

    public function __construct(public string $runId, public string $stage)
    {
        $this->tries = max(1, (int) config('dots.max_attempts'));
        $this->delays = self::jitteredDelays($this->tries - 1);
    }

    /**
     * Exponential backoff with jitter: min(base * 2^(n-1), cap) * random 50-100 %,
     * rounded up to whole seconds (the queue's resolution).
     *
     * @return array<int,int>
     */
    public static function jitteredDelays(int $count): array
    {
        $base = max(1, (int) config('dots.base_backoff_seconds'));
        $cap = max($base, (int) config('dots.max_backoff_seconds'));
        $out = [];
        for ($n = 1; $n <= $count; $n++) {
            $exp = min($base * (2 ** ($n - 1)), $cap);
            $out[] = max(1, (int) ceil($exp * (0.5 + random_int(0, 1000) / 2000)));
        }

        return $out ?: [$base];
    }

    /** @return array<int,int> */
    public function backoff(): array
    {
        return $this->delays;
    }

    public function handle(SummaryService $service): void
    {
        try {
            $service->executeStage($this->runId, $this->stage, $this->attempts(), $this->delays);
        } catch (PermanentFailure $e) {
            $this->fail($e);   // no retry; failed() routes it to manual review
        }
        // A TransientFailure propagates, so the queue retries it after backoff()
        // until $tries is reached, then calls failed().
    }

    public function failed(?Throwable $e): void
    {
        app(SummaryService::class)->routeToReview($this->runId, $this->stage, $e ?? new PermanentFailure('UNEXPECTED_ERROR', 'Unknown failure.'));
    }
}
