<?php

use App\Domain\SummaryScheduler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// The scheduler's tick: start runs for closed business dates that still need a summary.
Artisan::command('dots:tick', function (SummaryScheduler $scheduler) {
    $scheduler->tick();
    $this->info('Tick done; due dates: '.implode(', ', $scheduler->dueDates()));
})->purpose('Check for closed business dates that need a daily summary');

// Operator overview: database, queue and review-queue state at a glance.
Artisan::command('dots:status', function () {
    $this->line('Connection: '.DB::connection()->getDriverName().' / '.DB::connection()->getDatabaseName());
    $this->table(['Table', 'Rows'], collect(['transactions', 'daily_summaries', 'summary_runs', 'run_attempts',
        'review_items', 'deliveries', 'audit_logs', 'jobs', 'failed_jobs'])
        ->map(fn ($t) => [$t, DB::table($t)->count()])->all());
    $this->line('Open review items: '.DB::table('review_items')->where('status', 'open')->count());
    $this->line('Runs in progress: '.DB::table('summary_runs')->where('status', 'running')->count());
})->purpose('Show database, queue and review-queue state');

// Week 14: remove expired access tokens once a day.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->name('dots-prune-tokens');

$tick = SummaryScheduler::effectiveTick((int) config('dots.tick_seconds'));
// Week 17 (F-25, same fix as main's b206f03): the overlap lock expires after 2 minutes, so a tick cut off
// mid-way (MySQL stopped, scheduler killed) cannot block later ticks; Laravel's default lock lasts 24 hours.
$event = Schedule::command('dots:tick')->withoutOverlapping(2)->name('dots-tick');
match ($tick) {
    5 => $event->everyFiveSeconds(),
    10 => $event->everyTenSeconds(),
    15 => $event->everyFifteenSeconds(),
    20 => $event->everyTwentySeconds(),
    30 => $event->everyThirtySeconds(),
    default => $event->everyMinute(),
};
