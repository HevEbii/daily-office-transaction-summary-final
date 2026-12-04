<?php

namespace App\Http\Controllers\Api;

use App\Domain\BusinessCalendar;
use App\Domain\FaultInjector;
use App\Domain\SummaryScheduler;
use App\Domain\SummaryService;
use App\Domain\TransactionService;
use App\Models\AuditLog;
use App\Models\DailySummary;
use App\Models\ReviewItem;
use App\Models\SummaryRun;
use App\Models\Transaction;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Ids;
use App\Support\StructuredLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Routing\Controller;

/**
 * HTTP API. All responses are JSON; errors use the envelope
 * {"error": {"code", "message", "details"}} (see bootstrap/app.php).
 * Controllers hold no business rules: they call the services in app/Domain.
 */
class ApiController extends Controller
{
    public function __construct(
        private TransactionService $transactions,
        private SummaryService $summaries,
        private SummaryScheduler $scheduler,
    ) {}

    private function actor(Request $r): Actor
    {
        return $r->attributes->get('actor');
    }

    private function body(Request $r): array
    {
        $raw = trim($r->getContent());

        return $raw === '' ? [] : (array) json_decode($raw, true);
    }

    // --- Health, configuration, dashboard ------------------------------------

    public function health(): JsonResponse
    {
        // Week 14: public, so it reveals nothing internal (scheduler state needs sign-in).
        // Week 15 (HL-07): "ok" only if the database answers; otherwise 503 with no detail.
        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            StructuredLog::error('health.database_unreachable', 'Health check could not reach the database', ['exception' => $e::class]);

            return response()->json(['status' => 'degraded', 'time' => now()->toIso8601String()], 503);
        }

        return response()->json(['status' => 'ok', 'time' => now()->toIso8601String()]);
    }

    /**
     * Week 16: background-worker signal for monitoring, separate from readiness. The API can serve
     * requests while the queue worker or the scheduler is down, so this does not take the service out
     * of use; it tells the operator that summaries will not be generated or delivered. Public like
     * /api/health, so it gives states only, never counts or job details.
     */
    public function workers(): JsonResponse
    {
        try {
            // A job still in the table long after it became available is either waiting for a worker
            // or held by one that stopped (it stays reserved until retry_after); both mean no progress.
            $oldest = DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->min('available_at');
            $waitedFor = $oldest === null ? 0 : now()->getTimestamp() - (int) $oldest;
            $queue = $waitedFor > (int) config('dots.workers_queue_max_age_seconds') ? 'stalled' : 'ok';

            $last = Cache::get('dots:last_tick_at');
            $tick = SummaryScheduler::effectiveTick((int) config('dots.tick_seconds'));
            $limit = max(3 * $tick, (int) config('dots.workers_scheduler_max_age_seconds'));
            $scheduler = $last !== null && CarbonImmutable::parse($last)->diffInSeconds(now()) <= $limit ? 'ok' : 'stalled';
        } catch (\Throwable $e) {
            StructuredLog::error('health.workers_unknown', 'Background-worker check could not read the database', ['exception' => $e::class]);

            return response()->json(['status' => 'unknown', 'queue' => 'unknown', 'scheduler' => 'unknown', 'time' => now()->toIso8601String()], 503);
        }
        $ok = $queue === 'ok' && $scheduler === 'ok';
        if (! $ok) {
            StructuredLog::warn('health.workers_stalled', 'Background work is not progressing', ['queue' => $queue, 'scheduler' => $scheduler]);
        }

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'queue' => $queue, 'scheduler' => $scheduler,
            'time' => now()->toIso8601String()], $ok ? 200 : 503);
    }

    public function config(): JsonResponse
    {
        return response()->json([
            'cutoff' => BusinessCalendar::cutoffLabel(),
            'schedulerTickSeconds' => SummaryScheduler::effectiveTick((int) config('dots.tick_seconds')),
            'catchUpDays' => (int) config('dots.catch_up_days'),
            'maxAttempts' => (int) config('dots.max_attempts'),
            'baseBackoffMs' => (int) config('dots.base_backoff_seconds') * 1000,
            'maxBackoffMs' => (int) config('dots.max_backoff_seconds') * 1000,
            'devTools' => (bool) config('dots.dev_tools'),
            'transactionTypes' => config('dots.transaction_types'),
            'monetaryTypes' => config('dots.monetary_types'),
        ]);
    }

    public function dashboard(): JsonResponse
    {
        $today = BusinessCalendar::businessDateFor(now());
        $counts = Transaction::where('business_date', $today)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $latest = DailySummary::orderByDesc('business_date')->first();

        return response()->json([
            'businessDate' => $today,
            'counts' => [
                'total' => (int) $counts->sum(),
                'pending' => (int) ($counts['pending'] ?? 0),
                'completed' => (int) ($counts['completed'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ],
            'latestSummary' => $latest?->toApi(),
            'openReviewItems' => ReviewItem::where('status', ReviewItem::OPEN)->count(),
            'scheduler' => $this->scheduler->status(),
        ]);
    }

    // --- Transactions ----------------------------------------------------------

    public function listTransactions(Request $r): JsonResponse
    {
        $date = $r->query('date');
        $status = $r->query('status');
        if ($date !== null && ! BusinessCalendar::isValidDate($date)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'date must be YYYY-MM-DD.');
        }
        if ($status !== null && ! in_array($status, Transaction::STATUSES, true)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'Unknown status filter.');
        }
        $items = Transaction::query()
            ->when($date, fn ($q) => $q->where('business_date', $date))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('captured_at')->limit(500)->get();

        return response()->json(['items' => $items->map->toApi()->values(), 'count' => $items->count()]);
    }

    public function captureTransaction(Request $r): JsonResponse
    {
        [$txn, $replay] = $this->transactions->capture($this->body($r), $this->actor($r));

        return response()->json($txn->toApi() + ['replayed' => $replay], $replay ? 200 : 201);
    }

    public function updateTransactionStatus(Request $r, string $id): JsonResponse
    {
        return response()->json($this->transactions->updateStatus($id, $this->body($r), $this->actor($r))->toApi());
    }

    // --- Summaries -------------------------------------------------------------

    public function listSummaries(): JsonResponse
    {
        return response()->json(['items' => DailySummary::orderByDesc('business_date')->limit(120)->get()->map->toApi()->values()]);
    }

    public function showSummary(string $date): JsonResponse
    {
        $s = BusinessCalendar::isValidDate($date) ? DailySummary::where('business_date', $date)->first() : null;
        if (! $s) {
            throw new ApiError(404, 'NOT_FOUND', "No summary for {$date}.");
        }

        return response()->json($s->toApi());
    }

    public function runSummary(Request $r, string $date): JsonResponse
    {
        $force = ($this->body($r)['force'] ?? false) === true;
        $actor = $this->actor($r);
        if ($force && $actor->role !== 'admin') {
            throw new ApiError(403, 'FORBIDDEN', "The {$actor->role} role cannot perform this action.", ['allowedRoles' => ['admin']]);
        }
        $run = $this->summaries->start($date, SummaryService::MANUAL, $actor, $force);
        $run->load('attempts');

        return response()->json($run->toApi(), $run->status === SummaryRun::SKIPPED ? 200 : 202);
    }

    public function acknowledge(Request $r, string $date): JsonResponse
    {
        $note = $this->body($r)['note'] ?? null;
        $note = $note === null ? null : trim((string) $note);

        return response()->json($this->summaries->acknowledge($date, $note, $this->actor($r))->toApi());
    }

    // --- Automation: job runs, manual review, logs, audit ------------------------

    public function jobs(Request $r): JsonResponse
    {
        $date = $r->query('date');
        // Week 15 (HL-06): an invalid date used to be ignored silently, returning every job.
        if ($date !== null && ! BusinessCalendar::isValidDate((string) $date)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'date must be YYYY-MM-DD.');
        }
        $runs = SummaryRun::with('attempts')
            ->when($date, fn ($q) => $q->where('business_date', $date))
            ->orderByDesc('started_at')->orderByDesc('id')->limit(100)->get();

        return response()->json(['items' => $runs->map->toApi()->values()]);
    }

    public function reviewItems(Request $r): JsonResponse
    {
        $status = $r->query('status');
        if ($status !== null && ! in_array($status, [ReviewItem::OPEN, ReviewItem::RETRIED, ReviewItem::DISMISSED], true)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'Unknown status filter.');
        }
        $items = ReviewItem::query()->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')->limit(100)->get();

        return response()->json(['items' => $items->map->toApi()->values()]);
    }

    public function resolveReview(Request $r, string $id): JsonResponse
    {
        $body = $this->body($r);
        if ($body === []) {
            throw new ApiError(400, 'BAD_REQUEST', 'A JSON body is required.');
        }
        $note = isset($body['note']) ? trim((string) $body['note']) : null;
        [$item, $run] = $this->summaries->resolveReview($id, (string) ($body['action'] ?? ''), $note, $this->actor($r));
        $run?->load('attempts');

        return response()->json(['item' => $item->toApi(), 'run' => $run?->toApi()]);
    }

    public function logs(Request $r): JsonResponse
    {
        // Week 15 (HL-06): refuse bad values instead of clamping them silently.
        $raw = $r->query('limit', '200');
        if (! is_string($raw) || ! preg_match('/^\d{1,3}$/', $raw) || (int) $raw < 1 || (int) $raw > 500) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'limit must be a whole number from 1 to 500.');
        }
        $limit = (int) $raw;
        $level = $r->query('level');
        if ($level !== null && ! in_array($level, ['INFO', 'WARN', 'ERROR'], true)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'level must be INFO, WARN or ERROR.');
        }

        return response()->json(['items' => StructuredLog::recent($limit, $r->query('level'), $r->query('correlationId'))]);
    }

    public function audit(Request $r): JsonResponse
    {
        // Week 17 (UAT finding F-04): one entity's history, so the app can answer "who changed this, and when".
        $entityId = $r->query('entityId');
        if ($entityId !== null && (! is_string($entityId) || ! preg_match('/^[A-Za-z0-9\-]{1,40}$/', $entityId))) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'entityId must be 1 to 40 letters, digits or hyphens.');
        }
        $items = AuditLog::query()->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['items' => $items->map->toApi()->values()]);
    }

    // --- Demo tools (fault injection, sample data) --------------------------------

    public function getFaults(): JsonResponse
    {
        return response()->json(['modes' => FaultInjector::modes(), 'available' => FaultInjector::MODES]);
    }

    public function setFaults(Request $r): JsonResponse
    {
        $body = $this->body($r);
        if ($body === []) {
            throw new ApiError(400, 'BAD_REQUEST', 'A JSON body is required.');
        }
        // Week 15 (HL-03): check every entry first, so a refused request changes nothing.
        FaultInjector::setAll($body);
        StructuredLog::warn('dev.faults_changed', 'Fault injection updated', ['modes' => FaultInjector::modes(), 'actor' => $this->actor($r)->name]);

        return $this->getFaults();
    }

    public function seed(Request $r): JsonResponse
    {
        $body = $this->body($r);
        $date = $body['date'] ?? (last($this->scheduler->dueDates()) ?: now()->subDay()->format('Y-m-d'));
        if (! is_string($date) || ! BusinessCalendar::isValidDate($date) || ! BusinessCalendar::isClosed($date)) {
            throw new ApiError(422, 'VALIDATION_FAILED', 'Seed date must be a closed business date (YYYY-MM-DD).');
        }
        if (DailySummary::where('business_date', $date)->exists()) {
            throw new ApiError(409, 'ALREADY_SUMMARIZED', "{$date} already has a summary; seed a different date.");
        }

        $created = $this->seedTransactions($date, $this->actor($r));

        // Make the seeded date the earliest one the scheduler considers.
        $dayBefore = CarbonImmutable::parse($date)->subDay()->format('Y-m-d');
        $start = BusinessCalendar::cutoffOf($dayBefore);
        if (SummaryScheduler::startedAt()->gt($start)) {
            SummaryScheduler::setStartedAt($start);
        }
        StructuredLog::info('dev.seeded', 'Sample transactions created', ['businessDate' => $date, 'count' => $created]);

        return response()->json(['businessDate' => $date, 'created' => $created], 201);
    }

    private function seedTransactions(string $date, Actor $actor): int
    {
        mt_srand(crc32($date));
        $types = array_keys(config('dots.transaction_types'));
        $base = CarbonImmutable::parse($date, config('app.timezone'))->setTime(8, 0);
        $created = 0;
        for ($i = 1; $i <= 14; $i++) {
            $ref = 'SEED-'.str_replace('-', '', $date).'-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            if (Transaction::where('reference', $ref)->exists()) {
                continue;
            }
            $type = $types[mt_rand(0, count($types) - 1)];
            $roll = mt_rand(0, 9);
            $status = $roll < 7 ? Transaction::COMPLETED : ($roll < 9 ? Transaction::PENDING : Transaction::FAILED);
            $at = $base->addMinutes(30 * $i);
            Transaction::create([
                'id' => Ids::new('TXN'),
                'reference' => $ref,
                'type' => $type,
                'category' => config('dots.transaction_types')[$type],
                'status' => $status,
                'amount' => in_array($type, config('dots.monetary_types'), true) ? (float) (100 + mt_rand(0, 4899)) : null,
                'description' => 'Sample '.str_replace('_', ' ', $type),
                'business_date' => $date,
                'captured_by' => $actor->name,
                'failure_reason' => $status === Transaction::FAILED ? 'Client lacked a required document' : null,
                'captured_at' => $at,
            ]);
            $created++;
        }
        mt_srand();

        return $created;
    }
}
