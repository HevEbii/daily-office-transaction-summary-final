<?php

namespace Tests\Feature;

use App\Domain\FaultInjector;
use App\Domain\SummaryScheduler;
use App\Domain\SummaryService;
use App\Jobs\SummaryStageJob;
use App\Models\DailySummary;
use App\Models\Delivery;
use App\Models\ReviewItem;
use App\Models\RunAttempt;
use App\Models\SummaryRun;
use App\Support\Actor;
use App\Support\StructuredLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Week 13 automation: scheduled aggregation, duplicate prevention, retry with
 * backoff, manual review, worker-crash recovery, catch-up, acknowledgement.
 */
class AutomationTest extends TestCase
{
    private function captureSome(): void
    {
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0001', 'type' => 'payment', 'amount' => 250, 'status' => 'completed'])->assertCreated();
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0002', 'type' => 'inquiry', 'status' => 'pending'])->assertCreated();
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0003', 'type' => 'certification', 'status' => 'failed', 'failureReason' => 'Missing ID'])->assertCreated();
    }

    private function tickAndDrain(): void
    {
        app(SummaryScheduler::class)->tick();
        $this->drainQueue();
    }

    private function attemptsOf(string $date): array
    {
        $run = SummaryRun::where('business_date', $date)->where('trigger', '!=', 'manual')->orderBy('started_at')->firstOrFail();

        return RunAttempt::where('summary_run_id', $run->id)->orderBy('id')->get(['stage', 'outcome'])
            ->map(fn ($a) => "{$a->stage}:{$a->outcome}")->all();
    }

    public function test_scheduled_run_aggregates_and_delivers_one_summary(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        $this->tickAndDrain();

        $s = DailySummary::where('business_date', '2026-10-26')->firstOrFail();
        $this->assertSame(DailySummary::DELIVERED, $s->status);
        $this->assertSame(['total' => 3, 'completed' => 1, 'pending' => 1, 'failed' => 1], $s->totals);
        $this->assertEquals(250, $s->amount_completed);
        $this->assertEqualsCanonicalizing(['failed_transaction', 'pending_at_cutoff'], array_column($s->exceptions, 'kind'));
        $this->assertSame(1, Delivery::count());
        $this->assertSame(['aggregate:succeeded', 'deliver:succeeded'], $this->attemptsOf('2026-10-26'));
        $this->assertSame('schedule', SummaryRun::first()->trigger);
    }

    public function test_open_business_day_cannot_be_summarized(): void
    {
        $this->as('supervisor')->postJson('/api/summaries/2026-10-26/run')
            ->assertStatus(409)->assertJsonPath('error.code', 'DAY_NOT_CLOSED');
    }

    public function test_second_run_for_a_delivered_date_is_skipped(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        $this->tickAndDrain();
        $this->as('supervisor')->postJson('/api/summaries/2026-10-26/run')
            ->assertOk()->assertJson(['status' => 'skipped']);
        $this->tickAndDrain();   // the scheduler does not run it again either
        $this->assertSame(1, Delivery::count());
        $this->assertSame(2, SummaryRun::count());
    }

    public function test_transient_delivery_failure_recovers_on_retry_without_duplicate(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        FaultInjector::set('delivery', FaultInjector::TRANSIENT_ONCE);
        $this->tickAndDrain();

        $this->assertSame(['aggregate:succeeded', 'deliver:failed', 'deliver:succeeded'], $this->attemptsOf('2026-10-26'));
        $failed = RunAttempt::where('outcome', 'failed')->first();
        $this->assertSame('MAIL_GATEWAY_UNAVAILABLE', $failed->error_code);
        $this->assertTrue($failed->retryable);
        $this->assertGreaterThanOrEqual(1000, $failed->next_delay_ms);
        $this->assertLessThanOrEqual(2000, $failed->next_delay_ms);
        $this->assertSame(DailySummary::DELIVERED, DailySummary::first()->status);
        $this->assertSame(1, Delivery::count());
        $this->assertCount(1, $this->logEvents('job.recovered'));
    }

    public function test_persistent_transient_failure_stops_after_max_attempts_and_goes_to_review(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        FaultInjector::set('delivery', FaultInjector::TRANSIENT_ALWAYS);
        $this->tickAndDrain();

        $this->assertSame(['aggregate:succeeded', 'deliver:failed', 'deliver:failed', 'deliver:failed'], $this->attemptsOf('2026-10-26'));
        $this->assertSame(DailySummary::DELIVERY_FAILED, DailySummary::first()->status);
        $item = ReviewItem::sole();
        $this->assertSame('MAIL_GATEWAY_UNAVAILABLE', $item->error_code);
        $this->assertStringStartsWith('Gave up after 3 attempts', $item->message);
        $this->assertSame(SummaryRun::FAILED, SummaryRun::first()->status);
        $this->assertSame(0, Delivery::count());
    }

    public function test_permanent_failure_is_not_retried_then_supervisor_retry_delivers_only(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        FaultInjector::set('delivery', FaultInjector::PERMANENT);
        $this->tickAndDrain();

        $this->assertSame(['aggregate:succeeded', 'deliver:failed'], $this->attemptsOf('2026-10-26'));
        $this->assertNull(RunAttempt::where('outcome', 'failed')->first()->next_delay_ms);
        $item = ReviewItem::sole();
        $this->assertSame('RECIPIENT_REJECTED', $item->error_code);

        // The scheduler leaves a date with an open review item alone.
        $this->at('2026-10-26 17:30');
        $this->tickAndDrain();
        $this->assertSame(1, SummaryRun::count());

        // A person fixes the cause and retries: only delivery is repeated.
        FaultInjector::set('delivery', FaultInjector::NONE);
        $res = $this->as('supervisor', 'Sam')->postJson("/api/review-items/{$item->id}/resolve", ['action' => 'retry', 'note' => 'Recipient fixed'])
            ->assertOk()->assertJsonPath('item.status', 'retried')->assertJsonPath('run.stage', 'deliver');
        $this->drainQueue();
        $s = DailySummary::first();
        $this->assertSame(DailySummary::DELIVERED, $s->status);
        $this->assertSame(1, $s->version);
        $this->assertSame('manual_review_retry', SummaryRun::find($res->json('run.id'))->trigger);
        $this->assertSame(1, Delivery::count());
    }

    public function test_dismissing_a_review_item_requires_a_note(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        FaultInjector::set('delivery', FaultInjector::PERMANENT);
        $this->tickAndDrain();
        $id = ReviewItem::sole()->id;
        $this->as('supervisor')->postJson("/api/review-items/{$id}/resolve", ['action' => 'dismiss'])->assertStatus(422);
        $this->as('staff')->postJson("/api/review-items/{$id}/resolve", ['action' => 'dismiss', 'note' => 'Test day'])->assertStatus(403);
        $this->as('supervisor')->postJson("/api/review-items/{$id}/resolve", ['action' => 'dismiss', 'note' => 'Test day only'])
            ->assertOk()->assertJsonPath('item.status', 'dismissed');
    }

    public function test_worker_stopped_mid_attempt_is_resumed_by_the_queue(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        $run = app(SummaryService::class)->start('2026-10-26', SummaryService::SCHEDULE, Actor::scheduler());
        $this->drainQueue();   // finished; now replay the delivery stage as if a worker had died in it

        // Simulate: delivery job reserved by a worker that stopped, with its attempt left "running".
        SummaryRun::whereKey($run->id)->update(['status' => SummaryRun::RUNNING, 'stage' => 'deliver', 'finished_at' => null]);
        DailySummary::query()->update(['status' => DailySummary::GENERATED]);
        Delivery::query()->delete();
        RunAttempt::create(['summary_run_id' => $run->id, 'stage' => 'deliver', 'attempt' => 2, 'outcome' => 'running', 'started_at' => now()]);
        SummaryStageJob::dispatch($run->id, 'deliver');
        DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);

        // After retry_after the job is available again and the next attempt resumes the run.
        $this->at(now()->addSeconds((int) config('queue.connections.database.retry_after') + 1)->format('Y-m-d H:i:s'));
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->drainQueue();

        $this->assertSame(SummaryRun::SUCCEEDED, $run->fresh()->status);
        $this->assertSame(['interrupted', 'succeeded'], RunAttempt::where('summary_run_id', $run->id)->where('stage', 'deliver')
            ->where('attempt', 2)->orderBy('id')->pluck('outcome')->all());
        $this->assertSame(DailySummary::DELIVERED, DailySummary::first()->status);
        $this->assertSame(1, Delivery::count());
        $this->assertNotEmpty($this->logEvents('job.interrupted_detected'));
    }

    public function test_stale_run_without_a_queued_job_is_marked_interrupted_and_recovered(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        $run = app(SummaryService::class)->start('2026-10-26', SummaryService::SCHEDULE, Actor::scheduler());
        DB::table('jobs')->delete();   // the queued job was lost (e.g. jobs table cleared)

        $this->at('2026-10-26 17:30');   // more than DOTS_STALE_RUN_MINUTES later
        $this->tickAndDrain();

        $this->assertSame(SummaryRun::INTERRUPTED, $run->fresh()->status);
        $recovery = SummaryRun::where('id', '!=', $run->id)->sole();
        $this->assertSame('recovery', $recovery->trigger);
        $this->assertSame(SummaryRun::SUCCEEDED, $recovery->status);
        $this->assertSame(1, Delivery::count());
    }

    public function test_scheduler_catches_up_missed_days_inside_the_window(): void
    {
        $this->at('2026-10-28 18:00');
        $this->assertSame(['2026-10-26', '2026-10-27', '2026-10-28'], app(SummaryScheduler::class)->dueDates());
        $this->tickAndDrain();

        $this->assertSame(3, DailySummary::where('status', DailySummary::DELIVERED)->count());
        $triggers = SummaryRun::pluck('trigger')->countBy()->all();
        $this->assertSame(['catch_up' => 2, 'schedule' => 1], array_intersect_key($triggers, ['catch_up' => 0, 'schedule' => 0]));
    }

    public function test_backoff_grows_exponentially_is_capped_and_has_jitter(): void
    {
        config(['dots.base_backoff_seconds' => 2, 'dots.max_backoff_seconds' => 5]);
        for ($i = 0; $i < 50; $i++) {
            [$d1, $d2, $d3] = SummaryStageJob::jitteredDelays(3);
            $this->assertTrue($d1 >= 1 && $d1 <= 2, "d1={$d1}");
            $this->assertTrue($d2 >= 2 && $d2 <= 4, "d2={$d2}");
            $this->assertTrue($d3 >= 3 && $d3 <= 5, "d3={$d3}");   // capped at 5 s
        }
    }

    public function test_acknowledge_once_and_regeneration_rules(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        $this->tickAndDrain();

        // Only an administrator may force a regeneration; it bumps the version.
        $this->as('supervisor')->postJson('/api/summaries/2026-10-26/run', ['force' => true])->assertStatus(403);
        $this->as('admin')->postJson('/api/summaries/2026-10-26/run', ['force' => true])->assertStatus(202);
        $this->drainQueue();
        $this->assertSame(2, DailySummary::first()->version);
        $this->assertSame(2, Delivery::count());   // one per version

        $this->as('supervisor', 'Sam')->postJson('/api/summaries/2026-10-26/acknowledge', ['note' => 'Checked'])
            ->assertOk()->assertJson(['status' => 'acknowledged', 'acknowledgedBy' => 'Sam']);
        $this->as('supervisor')->postJson('/api/summaries/2026-10-26/acknowledge')
            ->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_ACKNOWLEDGED');
        $this->as('admin')->postJson('/api/summaries/2026-10-26/run', ['force' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_ACKNOWLEDGED');
    }

    public function test_logs_have_correlation_ids_and_no_secrets(): void
    {
        $this->captureSome();
        $this->at('2026-10-26 17:05');
        FaultInjector::set('delivery', FaultInjector::TRANSIENT_ONCE);
        $this->tickAndDrain();

        $runLines = array_filter(StructuredLog::recent(500), fn ($e) => isset($e['jobRunId']));
        $this->assertNotEmpty($runLines);
        foreach ($runLines as $e) {
            $this->assertArrayHasKey('correlationId', $e);
        }
        $raw = file_get_contents(StructuredLog::path());
        $this->assertDoesNotMatchRegularExpression('/password|token|bearer|Missing ID/i', $raw);   // no secrets, no free-text reasons
        $this->as('supervisor')->getJson('/api/logs?level=WARN')->assertOk()->assertJsonPath('items.0.level', 'WARN');
    }
}
