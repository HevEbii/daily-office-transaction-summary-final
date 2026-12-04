<?php

namespace App\Domain;

use App\Models\DailySummary;
use App\Models\RunAttempt;
use App\Models\SummaryRun;
use App\Support\Actor;
use App\Support\StructuredLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Time-based trigger for the daily summary, run by Laravel's scheduler
 * (`php artisan schedule:work` → `dots:tick`).
 *
 * Every tick it looks at the closed business dates inside the catch-up window
 * (oldest first) and starts a run for any date that has no delivered summary,
 * is not already running, and has no open manual-review item. Because the
 * decision is based on what is stored in MySQL, not on the clock hitting
 * 17:00 exactly, a missed tick, a restart or downtime over the cutoff is
 * recovered on the next tick.
 */
final class SummaryScheduler
{
    public function __construct(private SummaryService $summaries) {}

    /** When automation started; dates before it are never caught up. */
    public static function startedAt(): CarbonImmutable
    {
        $value = DB::table('app_settings')->where('key', 'automation_started_at')->value('value');
        if ($value === null) {
            $value = now()->toIso8601String();
            DB::table('app_settings')->insertOrIgnore(['key' => 'automation_started_at', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            $value = DB::table('app_settings')->where('key', 'automation_started_at')->value('value');
        }

        return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
    }

    public static function setStartedAt(CarbonImmutable $at): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'automation_started_at'], ['value' => $at->toIso8601String(), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Closed business dates eligible for automatic runs, oldest first. */
    public function dueDates(): array
    {
        $now = now();
        $today = $now->copy()->setTimezone(config('app.timezone'))->format('Y-m-d');
        $latestClosed = BusinessCalendar::businessDateFor($now) === $today
            ? CarbonImmutable::parse($today)->subDay()->format('Y-m-d')
            : $today;
        $firstEligible = BusinessCalendar::businessDateFor(self::startedAt());

        $out = [];
        $d = CarbonImmutable::parse($latestClosed);
        for ($i = 0; $i < (int) config('dots.catch_up_days'); $i++) {
            $key = $d->format('Y-m-d');
            if ($key < $firstEligible) {
                break;
            }
            $out[] = $key;
            $d = $d->subDay();
        }

        return array_reverse($out);
    }

    public function tick(): void
    {
        Cache::forever('dots:last_tick_at', now()->toIso8601String());
        $this->recoverStale();

        $due = $this->dueDates();
        foreach ($due as $date) {
            $summary = DailySummary::where('business_date', $date)->first();
            $needsRun = ! $summary || $summary->status === DailySummary::GENERATED;
            if (! $needsRun || $this->summaries->isRunning($date) || $this->summaries->hasOpenReview($date)) {
                continue;
            }
            $wasInterrupted = SummaryRun::where('business_date', $date)->where('status', SummaryRun::INTERRUPTED)->exists();
            $trigger = $wasInterrupted ? SummaryService::RECOVERY
                : ($date === end($due) ? SummaryService::SCHEDULE : SummaryService::CATCH_UP);
            try {
                $this->summaries->start($date, $trigger, Actor::scheduler());
            } catch (Throwable $e) {
                StructuredLog::error('scheduler.start_failed', $e->getMessage(), ['businessDate' => $date]);
            }
        }
    }

    /**
     * A run marked "running" with no progress for DOTS_STALE_RUN_MINUTES and no
     * queued job left (for example, the jobs table was cleared or the job was
     * lost) is marked interrupted; the next tick resumes the date (trigger
     * "recovery"). Runs whose job is still waiting in the queue are left alone.
     */
    public function recoverStale(): int
    {
        $limit = now()->subMinutes((int) config('dots.stale_run_minutes'));
        $count = 0;
        $stale = SummaryRun::where('status', SummaryRun::RUNNING)->where('updated_at', '<', $limit)->get();
        foreach ($stale as $run) {
            $queued = DB::table('jobs')->where('payload', 'like', '%'.$run->id.'%')->exists();
            if ($queued) {
                continue;
            }
            RunAttempt::where('summary_run_id', $run->id)->where('outcome', 'running')
                ->update(['outcome' => 'interrupted', 'finished_at' => now()]);
            $run->update([
                'status' => SummaryRun::INTERRUPTED,
                'finished_at' => now(),
                'outcome' => "Stopped during stage \"{$run->stage}\" with no queued job. Will be resumed by the scheduler.",
            ]);
            StructuredLog::warn('job.interrupted_detected', 'Found a run left in running state with no queued job', $run->logFields());
            $count++;
        }

        return $count;
    }

    public function status(): array
    {
        $now = now();
        $current = BusinessCalendar::businessDateFor($now);
        $last = Cache::get('dots:last_tick_at');
        $tick = (int) config('dots.tick_seconds');

        return [
            'cutoff' => BusinessCalendar::cutoffLabel(),
            'currentBusinessDate' => $current,
            'nextCutoffAt' => BusinessCalendar::cutoffOf($current)->toIso8601String(),
            'lastTickAt' => $last,
            'nextTickAt' => $last ? CarbonImmutable::parse($last)->addSeconds(self::effectiveTick($tick))->toIso8601String() : null,
            'running' => SummaryRun::where('status', SummaryRun::RUNNING)->pluck('business_date')
                ->map(fn ($d) => $d->format('Y-m-d'))->values()->all(),
        ];
    }

    /** Laravel's scheduler supports these sub-minute frequencies. */
    public static function effectiveTick(int $seconds): int
    {
        foreach ([5, 10, 15, 20, 30] as $allowed) {
            if ($seconds <= $allowed) {
                return $allowed;
            }
        }

        return 60;
    }
}
