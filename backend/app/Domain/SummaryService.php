<?php

namespace App\Domain;

use App\Jobs\SummaryStageJob;
use App\Models\AuditLog;
use App\Models\DailySummary;
use App\Models\Delivery;
use App\Models\ReviewItem;
use App\Models\RunAttempt;
use App\Models\SummaryRun;
use App\Models\Transaction;
use App\Security\SealedDelivery;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Ids;
use App\Support\StructuredLog;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Daily summary job: aggregate -> store -> deliver. Each stage runs as a queued
 * job (SummaryStageJob) that Laravel retries with bounded backoff on a
 * TransientFailure. Permanent failures and exhausted retries create a
 * manual-review item instead of retrying forever.
 */
final class SummaryService
{
    public const SCHEDULE = 'schedule';

    public const CATCH_UP = 'catch_up';

    public const RECOVERY = 'recovery';

    public const MANUAL = 'manual';

    public const REVIEW_RETRY = 'manual_review_retry';

    // -----------------------------------------------------------------------
    // Planning and starting a run
    // -----------------------------------------------------------------------

    /**
     * Decides whether a run should happen, records it, and queues its first
     * stage. Returns immediately; the queue worker does the work.
     */
    public function start(string $date, string $trigger, Actor $actor, bool $force = false): SummaryRun
    {
        if (! BusinessCalendar::isValidDate($date)) {
            throw ApiError::validation('Date must be YYYY-MM-DD.', ['date' => 'Use the format YYYY-MM-DD.']);
        }
        if (! BusinessCalendar::isClosed($date)) {
            throw new ApiError(409, 'DAY_NOT_CLOSED',
                "Business date {$date} closes at ".BusinessCalendar::cutoffLabel().'; it cannot be summarized yet.');
        }

        // One planner at a time per date, so two requests cannot both start a run.
        return Cache::lock("dots:plan:{$date}", 10)->block(5, function () use ($date, $trigger, $actor, $force) {
            if ($this->isRunning($date)) {
                throw new ApiError(409, 'JOB_ALREADY_RUNNING', "A summary run for {$date} is in progress.");
            }

            $existing = DailySummary::where('business_date', $date)->first();
            $plan = $this->plan($existing, $trigger, $force);
            $run = new SummaryRun([
                'id' => Ids::new('JOB'),
                'job' => 'daily_summary',
                'business_date' => $date,
                'trigger' => $trigger,
                'correlation_id' => StructuredLog::$requestId ?? Ids::new('COR'),
                'status' => SummaryRun::RUNNING,
                'stage' => $plan === 'deliverOnly' ? 'deliver' : 'aggregate',
                'plan' => $plan,
                'summary_version' => match ($plan) {
                    'full' => ($existing?->version ?? 0) + 1,
                    default => $existing?->version,
                },
                'actor' => $actor->name,
                'started_at' => now(),
            ]);

            if ($plan === 'skip') {
                $run->fill([
                    'status' => SummaryRun::SKIPPED,
                    'stage' => 'none',
                    'finished_at' => now(),
                    'outcome' => "Duplicate prevented: summary v{$existing->version} is already {$existing->status}.",
                ])->save();
                StructuredLog::info('job.duplicate_prevented', $run->outcome, $run->logFields());

                return $run;
            }

            $run->save();
            StructuredLog::info('job.started', 'Daily summary run started', $run->logFields() + ['plan' => $plan, 'actor' => $actor->name]);
            SummaryStageJob::dispatch($run->id, $run->stage);

            return $run;
        });
    }

    private function plan(?DailySummary $existing, string $trigger, bool $force): string
    {
        if (! $existing) {
            return 'full';
        }
        if ($force) {
            if ($existing->status === DailySummary::ACKNOWLEDGED) {
                throw new ApiError(409, 'ALREADY_ACKNOWLEDGED',
                    "Summary for {$existing->business_date->format('Y-m-d')} was acknowledged and can no longer be regenerated.");
            }

            return 'full';
        }

        return match ($existing->status) {
            // Aggregated but never delivered (e.g. worker stopped): resume delivery.
            DailySummary::GENERATED => 'deliverOnly',
            // Only a human decision re-attempts a permanently failed delivery.
            DailySummary::DELIVERY_FAILED => in_array($trigger, [self::REVIEW_RETRY, self::MANUAL], true) ? 'deliverOnly' : 'skip',
            default => 'skip',
        };
    }

    public function isRunning(string $date): bool
    {
        return SummaryRun::where('business_date', $date)->where('status', SummaryRun::RUNNING)->exists();
    }

    public function hasOpenReview(string $date): bool
    {
        return ReviewItem::where('business_date', $date)->where('status', ReviewItem::OPEN)->exists();
    }

    // -----------------------------------------------------------------------
    // Executing a stage (called by SummaryStageJob on the queue worker)
    // -----------------------------------------------------------------------

    /**
     * @param  int  $attempt  1-based attempt number from the queue
     * @param  array<int,int>  $delays  backoff in seconds after attempt 1, 2, ...
     */
    public function executeStage(string $runId, string $stage, int $attempt, array $delays): void
    {
        $run = SummaryRun::find($runId);
        if (! $run || $run->status !== SummaryRun::RUNNING || $run->stage !== $stage) {
            return; // already finished or moved on: nothing to do (idempotent)
        }

        // An attempt still marked "running" means a worker stopped in the middle of it.
        $stuck = $run->attempts()->where('outcome', 'running')->get();
        foreach ($stuck as $old) {
            $old->update(['outcome' => 'interrupted', 'finished_at' => now()]);
            StructuredLog::warn('job.interrupted_detected', 'Found an attempt left running; resuming', $run->logFields() + ['attempt' => $old->attempt]);
        }

        $row = RunAttempt::create([
            'summary_run_id' => $run->id,
            'stage' => $stage,
            'attempt' => $attempt,
            'outcome' => 'running',
            'started_at' => now(),
        ]);
        $run->touch();

        $t0 = microtime(true);
        try {
            FaultInjector::check($stage === 'aggregate' ? 'aggregation' : 'delivery');
            $stage === 'aggregate' ? $this->aggregate($run) : $this->deliver($run);
        } catch (JobFailure $f) {
            $this->attemptFailed($run, $row, $f, $attempt, $delays);
            throw $f;
        } catch (Throwable $e) {
            // Unexpected bug or infrastructure error: never silently lost.
            // The raw message (which may contain SQL) stays in the protected log only.
            StructuredLog::error('job.unexpected_error', mb_substr($e->getMessage(), 0, 300), $run->logFields() + ['exception' => $e::class]);
            $f = new PermanentFailure('UNEXPECTED_ERROR', 'Unexpected '.class_basename($e).'; details are in the protected log (correlation ID '.$run->correlation_id.').');
            $this->attemptFailed($run, $row, $f, $attempt, $delays);
            throw $f;
        }

        $row->update(['outcome' => 'succeeded', 'finished_at' => now()]);
        StructuredLog::info('job.stage_completed', "Stage {$stage} completed", $run->logFields() + [
            'attempt' => $attempt,
            'durationMs' => (int) round((microtime(true) - $t0) * 1000),
        ]);

        if ($stage === 'aggregate') {
            $run->update(['stage' => 'deliver']);
            SummaryStageJob::dispatch($run->id, 'deliver');

            return;
        }

        $run->update([
            'status' => SummaryRun::SUCCEEDED,
            'finished_at' => now(),
            'outcome' => "Summary v{$run->summary_version} delivered to ".config('dots.summary_recipient').'.',
        ]);
        $retried = $run->attempts()->whereIn('outcome', ['failed', 'interrupted'])->exists();
        StructuredLog::info($retried ? 'job.recovered' : 'job.succeeded',
            $retried ? 'Run succeeded after failed or interrupted attempt(s)' : 'Run succeeded',
            $run->logFields() + [
                'attemptsUsed' => $run->attempts()->count(),
                'durationMs' => (int) $run->started_at->diffInMilliseconds(now()),
            ]);
    }

    private function attemptFailed(SummaryRun $run, RunAttempt $row, JobFailure $f, int $attempt, array $delays): void
    {
        $max = (int) config('dots.max_attempts');
        $willRetry = $f->retryable() && $attempt < $max;
        $nextDelayMs = $willRetry ? (($delays[$attempt - 1] ?? end($delays)) * 1000) : null;
        $row->update([
            'outcome' => 'failed',
            'error_code' => $f->errorCode,
            'error' => mb_substr($f->getMessage(), 0, 300),
            'retryable' => $f->retryable(),
            'next_delay_ms' => $nextDelayMs,
            'finished_at' => now(),
        ]);
        StructuredLog::warn('job.attempt_failed', $f->getMessage(), $run->logFields() + [
            'attempt' => $attempt,
            'maxAttempts' => $max,
            'errorCode' => $f->errorCode,
            'retryable' => $f->retryable(),
            'nextDelayMs' => $nextDelayMs,
        ]);
    }

    private function aggregate(SummaryRun $run): void
    {
        $date = $run->business_date->format('Y-m-d');
        $items = Transaction::where('business_date', $date)->get();

        $totals = ['total' => $items->count(), 'completed' => 0, 'pending' => 0, 'failed' => 0];
        $byCategory = [];
        $amountCompleted = 0.0;
        $exceptions = [];

        foreach ($items as $t) {
            $totals[$t->status]++;
            $byCategory[$t->category] ??= ['completed' => 0, 'pending' => 0, 'failed' => 0, 'amount' => 0];
            $byCategory[$t->category][$t->status]++;
            if ($t->status === Transaction::COMPLETED && $t->amount !== null) {
                $byCategory[$t->category]['amount'] = round($byCategory[$t->category]['amount'] + $t->amount, 2);
                $amountCompleted += $t->amount;
            }
            if ($t->status === Transaction::FAILED) {
                $exceptions[] = ['kind' => 'failed_transaction', 'transactionId' => $t->id, 'reference' => $t->reference,
                    'category' => $t->category, 'detail' => $t->failure_reason ?? 'No reason recorded'];
            } elseif ($t->status === Transaction::PENDING) {
                $exceptions[] = ['kind' => 'pending_at_cutoff', 'transactionId' => $t->id, 'reference' => $t->reference,
                    'category' => $t->category, 'detail' => 'Still pending when the business day closed.'];
            }
        }

        // Integrity check: per-status counts must add up to the total.
        if ($totals['total'] !== $totals['completed'] + $totals['pending'] + $totals['failed']) {
            throw new PermanentFailure('INCONSISTENT_SOURCE_DATA', 'Status counts do not add up to the total.');
        }

        $summary = DB::transaction(function () use ($run, $date, $totals, $byCategory, $amountCompleted, $exceptions) {
            $previous = DailySummary::where('business_date', $date)->lockForUpdate()->first();
            $fromStatus = $previous?->status;
            $fields = [
                'version' => $run->summary_version,       // fixed at planning time, so a repeated attempt does not bump it
                'status' => DailySummary::GENERATED,
                'totals' => $totals,
                'by_category' => $byCategory,
                'amount_completed' => round($amountCompleted, 2),
                'exceptions' => $exceptions,
                'generated_at' => now(),
                'generated_by' => $run->actor,
                'delivered_at' => null,
                'delivery_id' => null,
            ];
            if ($previous) {
                $previous->update($fields);
                $summary = $previous;
            } else {
                $summary = DailySummary::create(['id' => Ids::new('SUM'), 'business_date' => $date] + $fields);
            }
            AuditLog::record(new Actor($run->actor, $run->actor === 'scheduler' ? 'system' : 'user'),
                $previous ? 'summary.regenerated' : 'summary.generated', 'summary', $summary->id,
                $fromStatus, DailySummary::GENERATED, $run->correlation_id);

            return $summary;
        });

        StructuredLog::info('summary.generated', 'Summary aggregated and stored', $run->logFields() + [
            'version' => $summary->version,
            'totals' => $totals,
            'exceptionCount' => count($exceptions),
        ]);
    }

    private function deliver(SummaryRun $run): void
    {
        $date = $run->business_date->format('Y-m-d');
        $summary = DailySummary::where('business_date', $date)->firstOrFail();
        // Idempotent delivery: one outbox entry per summary version, so a retry
        // after an ambiguous failure never sends the same summary twice.
        $key = "summary:{$date}:v{$summary->version}";
        $recipient = config('dots.summary_recipient');

        $delivery = Delivery::where('idempotency_key', $key)->first();
        if ($delivery) {
            StructuredLog::info('delivery.duplicate_prevented', 'Summary version already delivered', $run->logFields() + ['idempotencyKey' => $key]);
        } else {
            $subject = "Daily Office Transaction Summary - {$date}";
            $sealed = null;
            if (SealedDelivery::enabled()) {
                // Week 14: AES-256-GCM envelope over HTTPS to the receiver (DR-11).
                $sealed = app(SealedDelivery::class)->send($summary, $key);
            } else {
                // Week 13 behaviour when no receiver is configured: the log mailer.
                Mail::raw($this->mailBody($summary), function ($m) use ($recipient, $subject) {
                    $m->to($recipient)->subject($subject);
                });
            }
            try {
                $delivery = Delivery::create([
                    'id' => Ids::new('DLV'),
                    'idempotency_key' => $key,
                    'summary_id' => $summary->id,
                    'channel' => $sealed['channel'] ?? 'log-mailer',
                    'message_id' => $sealed['messageId'] ?? null,
                    'key_id' => $sealed['keyId'] ?? null,
                    'recipient' => $recipient,
                    'subject' => $subject,
                    'sent_at' => now(),
                ]);
            } catch (QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                $delivery = Delivery::where('idempotency_key', $key)->firstOrFail();
            }
            StructuredLog::info('delivery.sent', 'Summary delivered', $run->logFields() + ['idempotencyKey' => $key, 'recipient' => $recipient]);
        }

        $from = $summary->status;
        $summary->update(['status' => DailySummary::DELIVERED, 'delivered_at' => now(), 'delivery_id' => $delivery->id]);
        AuditLog::record(Actor::scheduler(), 'summary.delivered', 'summary', $summary->id, $from, DailySummary::DELIVERED, $run->correlation_id);
    }

    private function mailBody(DailySummary $s): string
    {
        $t = $s->totals;

        return "Business date {$s->business_date->format('Y-m-d')} (version {$s->version})\n"
            ."Total {$t['total']}: completed {$t['completed']}, pending {$t['pending']}, failed {$t['failed']}\n"
            .'Amount collected: PHP '.number_format($s->amount_completed, 2)."\n"
            .'Exceptions: '.count($s->exceptions)."\n";
    }

    /** Called when a stage fails permanently or runs out of attempts. */
    public function routeToReview(string $runId, string $stage, Throwable $e): void
    {
        $run = SummaryRun::find($runId);
        if (! $run || $run->status !== SummaryRun::RUNNING) {
            return;
        }
        $attempts = $run->attempts()->where('stage', $stage)->count();
        [$code, $message] = match (true) {
            $e instanceof TransientFailure => [$e->errorCode, "Gave up after {$attempts} attempts: {$e->getMessage()}"],
            $e instanceof JobFailure => [$e->errorCode, $e->getMessage()],
            $e instanceof MaxAttemptsExceededException => ['INTERRUPTED_TOO_OFTEN', 'The worker stopped during this stage too many times.'],
            default => ['UNEXPECTED_ERROR', 'Unexpected '.class_basename($e).'; details are in the protected log.'],
        };

        DB::transaction(function () use ($run, $stage, $code, $message, $attempts) {
            $item = ReviewItem::create([
                'id' => Ids::new('REV'),
                'summary_run_id' => $run->id,
                'business_date' => $run->business_date->format('Y-m-d'),
                'stage' => $stage,
                'error_code' => $code,
                'message' => mb_substr($message, 0, 300),
                'attempts' => $attempts,
                'status' => ReviewItem::OPEN,
            ]);
            if ($stage === 'deliver' && ($summary = DailySummary::where('business_date', $run->business_date->format('Y-m-d'))->first())) {
                $from = $summary->status;
                $summary->update(['status' => DailySummary::DELIVERY_FAILED]);
                AuditLog::record(Actor::scheduler(), 'summary.delivery_failed', 'summary', $summary->id, $from, DailySummary::DELIVERY_FAILED, $run->correlation_id);
            }
            $run->update([
                'status' => SummaryRun::FAILED,
                'finished_at' => now(),
                'outcome' => mb_substr("{$code}: {$message}", 0, 500),
                'review_item_id' => $item->id,
            ]);
            StructuredLog::error('job.routed_to_manual_review', 'Permanent failure; waiting for a human decision', $run->logFields() + [
                'errorCode' => $code,
                'reviewItemId' => $item->id,
                'retryable' => false,
                'attemptsUsed' => $attempts,
            ]);
        });
    }

    // -----------------------------------------------------------------------
    // Human actions
    // -----------------------------------------------------------------------

    public function acknowledge(string $date, ?string $note, Actor $actor): DailySummary
    {
        if ($note !== null && mb_strlen($note) > 300) {
            throw ApiError::validation('Note is too long.', ['note' => 'At most 300 characters.']);
        }

        return DB::transaction(function () use ($date, $note, $actor) {
            $s = DailySummary::where('business_date', $date)->lockForUpdate()->first();
            if (! $s) {
                throw new ApiError(404, 'NOT_FOUND', "No summary for {$date}.");
            }
            if ($s->status === DailySummary::ACKNOWLEDGED) {
                throw new ApiError(409, 'ALREADY_ACKNOWLEDGED', "Already acknowledged by {$s->acknowledged_by}.");
            }
            if ($s->status !== DailySummary::DELIVERED) {
                throw new ApiError(409, 'NOT_DELIVERED', "Only delivered summaries can be acknowledged (current: {$s->status}).");
            }
            $from = $s->status;
            $s->update([
                'status' => DailySummary::ACKNOWLEDGED,
                'acknowledged_by' => $actor->name,
                'acknowledged_at' => now(),
                'acknowledgement_note' => ($note === null || $note === '') ? null : $note,
            ]);
            AuditLog::record($actor, 'summary.acknowledged', 'summary', $s->id, $from, DailySummary::ACKNOWLEDGED, StructuredLog::$requestId);
            StructuredLog::info('summary.acknowledged', 'Supervisor acknowledged the summary', ['businessDate' => $date, 'actor' => $actor->name]);

            return $s;
        });
    }

    /**
     * Resolves a manual-review item: "retry" starts a new run, "dismiss" closes
     * it with a mandatory note explaining the human decision.
     *
     * @return array{0: ReviewItem, 1: ?SummaryRun}
     */
    public function resolveReview(string $id, string $action, ?string $note, Actor $actor): array
    {
        $item = ReviewItem::find($id);
        if (! $item) {
            throw new ApiError(404, 'NOT_FOUND', "Review item {$id} not found.");
        }
        if ($item->status !== ReviewItem::OPEN) {
            throw new ApiError(409, 'ALREADY_RESOLVED', "Item is already {$item->status}.");
        }
        if (! in_array($action, ['retry', 'dismiss'], true)) {
            throw ApiError::validation('Action must be retry or dismiss.', ['action' => 'Must be retry or dismiss.']);
        }
        if ($action === 'dismiss' && mb_strlen(trim((string) $note)) < 5) {
            throw ApiError::validation('Explain why the item is dismissed.', ['note' => 'At least 5 characters.']);
        }
        if ($note !== null && mb_strlen($note) > 200) {
            throw ApiError::validation('Some fields are invalid.', ['note' => 'At most 200 characters.']);
        }

        // Resolve first, so the new run is not blocked by its own open item.
        $item->update([
            'status' => $action === 'retry' ? ReviewItem::RETRIED : ReviewItem::DISMISSED,
            'resolved_by' => $actor->name,
            'resolved_at' => now(),
            'note' => $note,
        ]);
        $run = null;
        if ($action === 'retry') {
            try {
                $run = $this->start($item->business_date->format('Y-m-d'), self::REVIEW_RETRY, $actor);
            } catch (Throwable $e) {
                $item->update(['status' => ReviewItem::OPEN, 'resolved_by' => null, 'resolved_at' => null, 'note' => null]);
                throw $e;
            }
        }
        AuditLog::record($actor, "review.{$action}", 'review_item', $id, ReviewItem::OPEN, $item->status, StructuredLog::$requestId);
        StructuredLog::info('review.resolved', 'Manual review item resolved', [
            'reviewItemId' => $id, 'action' => $action, 'actor' => $actor->name, 'newJobRunId' => $run?->id,
        ]);

        return [$item, $run];
    }
}
