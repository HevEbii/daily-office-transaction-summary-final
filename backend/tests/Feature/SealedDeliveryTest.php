<?php

namespace Tests\Feature;

use App\Domain\FaultInjector;
use App\Models\DailySummary;
use App\Models\Delivery;
use App\Models\ReviewItem;
use App\Security\Envelope;
use App\Security\KeyRing;
use App\Security\SealedDelivery;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Week 14: the receiver over HTTP, and the sender's sealed delivery inside the
 * real summary job (queue, retries, manual review). The sender's HTTP calls are
 * routed in-process to this app's receiver routes, so both sides are exercised.
 */
class SealedDeliveryTest extends TestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = random_bytes(32);
        config([
            'dots.receiver_enabled' => true,
            'dots.receiver_keys' => 'k1:'.base64_encode($this->key),
            'dots.receiver_url' => 'https://receiver.test',
            'dots.tls_ca' => __FILE__,
            'dots.delivery_key_id' => 'k1',
            'dots.delivery_key' => base64_encode($this->key),
        ]);
    }

    private function seal(?array $payload = null, ?string $key = null, string $kid = 'k1', int $ttl = 300): array
    {
        return Envelope::seal($payload ?? ['idempotencyKey' => 'summary:2026-10-25:v1', 'businessDate' => '2026-10-25', 'totals' => ['total' => 3]],
            $kid, $key ?? $this->key, now(), $ttl);
    }

    /** Sends the sender's HTTP calls to this app's own /receiver routes. */
    private function routeSenderToReceiver(): void
    {
        Http::fake(function (Request $r) {
            $res = $this->postJson('/receiver/inbox', $r->data());

            return Http::response($res->json(), $res->status());
        });
    }

    private function captureAndClose(): void
    {
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0001', 'type' => 'payment', 'amount' => 250, 'status' => 'completed'])->assertCreated();
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0002', 'type' => 'certification', 'status' => 'failed', 'failureReason' => 'Private reason text'])->assertCreated();
        $this->at('2026-10-26 17:05');
    }

    private function runAndDrain(): void
    {
        $this->artisan('dots:tick');
        $this->drainQueue();
    }

    // --- Receiver over HTTP -------------------------------------------------------

    public function test_s30_a_valid_envelope_is_accepted_and_stored(): void
    {
        $this->postJson('/receiver/inbox', $this->seal())->assertStatus(201)->assertJsonPath('status', 'accepted');
        $row = DB::table('receiver_inbox')->sole();
        $this->assertSame('2026-10-25', json_decode($row->payload, true)['businessDate']);
    }

    public function test_s31_s32_s33_tampered_or_wrong_key_envelopes_are_refused_alike(): void
    {
        $e = $this->seal();
        $c = base64_decode($e['c']);
        $c[0] = chr(ord($c[0]) ^ 1);
        $cases = [
            ['c' => base64_encode($c)] + $e,
            ['exp' => '2030-01-01T00:00:00.000Z'] + $e,
            $this->seal(null, random_bytes(32)),
            $this->seal(null, null, 'k9'),
        ];
        foreach ($cases as $bad) {
            $this->postJson('/receiver/inbox', $bad)->assertStatus(400)
                ->assertJsonPath('error.code', 'INVALID_ENVELOPE')
                ->assertJsonPath('error.message', 'The message could not be authenticated.');
        }
        $this->assertSame(0, DB::table('receiver_inbox')->count());
    }

    public function test_s34_the_same_envelope_twice_is_a_replay(): void
    {
        $e = $this->seal();
        $this->postJson('/receiver/inbox', $e)->assertStatus(201);
        $this->postJson('/receiver/inbox', $e)->assertStatus(409)->assertJsonPath('error.code', 'REPLAYED');
        $this->assertSame(1, DB::table('receiver_inbox')->count());
    }

    public function test_s35_a_genuine_envelope_after_expiry_is_refused(): void
    {
        $e = $this->seal();
        $this->at('2026-10-26 09:05');
        $this->postJson('/receiver/inbox', $e)->assertStatus(400)->assertJsonPath('error.code', 'EXPIRED');
        $this->assertSame(0, DB::table('receiver_inbox')->count());
    }

    public function test_s36_a_new_envelope_with_the_same_delivery_key_is_recorded_once(): void
    {
        $this->postJson('/receiver/inbox', $this->seal())->assertStatus(201);
        $this->postJson('/receiver/inbox', $this->seal())->assertStatus(200)->assertJsonPath('status', 'duplicate');
        $this->assertSame(1, DB::table('receiver_inbox')->count());
    }

    public function test_s42_replay_is_refused_because_seen_ids_are_stored_in_mysql(): void
    {
        $e = $this->seal();
        $this->postJson('/receiver/inbox', $e)->assertStatus(201);
        $this->assertSame(1, DB::table('receiver_seen_messages')->where('message_id', $e['mid'])->count());
        $this->app->forgetInstance(\App\Security\Receiver::class);   // nothing is kept in memory
        $this->postJson('/receiver/inbox', $e)->assertStatus(409);
    }

    public function test_s46_the_receiver_process_does_not_serve_the_api(): void
    {
        config(['dots.api_enabled' => false]);
        $this->getJson('/api/health')->assertStatus(404);
        $this->getJson('/receiver/health')->assertOk();
    }

    // --- Sender inside the real summary job ---------------------------------------

    public function test_normal_run_delivers_a_sealed_summary_to_the_receiver(): void
    {
        $this->routeSenderToReceiver();
        $this->captureAndClose();
        $this->runAndDrain();
        $this->assertSame(DailySummary::DELIVERED, DailySummary::sole()->status);
        $payload = json_decode(DB::table('receiver_inbox')->sole()->payload, true);
        $this->assertSame(2, $payload['totals']['total']);
        $d = Delivery::sole();
        $this->assertSame('sealed-https', $d->channel);
        $this->assertStringStartsWith('MSG-', $d->message_id);
    }

    public function test_ut16_09_a_busy_days_summary_over_16_kib_is_still_delivered(): void
    {
        // Week 16 (ISSUE-W16-007): the deadline peak's summary listed 338 exceptions and was refused
        // with 413 by the 16 KiB body limit meant for the API's own inputs.
        $rows = [];
        for ($i = 1; $i <= 300; $i++) {
            $rows[] = ['id' => sprintf('TXN-UT1609-%04d', $i), 'reference' => sprintf('UT1609-%05d', $i), 'type' => 'certification',
                'category' => 'Records', 'status' => 'failed', 'amount' => null, 'description' => '', 'business_date' => '2026-10-26',
                'captured_by' => 'Tester', 'failure_reason' => 'Requirement incomplete', 'captured_at' => now(),
                'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('transactions')->insert($rows);
        $this->routeSenderToReceiver();
        $this->at('2026-10-26 17:05');
        $this->runAndDrain();

        $this->assertSame(DailySummary::DELIVERED, DailySummary::sole()->status);
        $this->assertCount(300, json_decode(DB::table('receiver_inbox')->sole()->payload, true)['exceptions']);
        // The API's own limit is unchanged.
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'UT1609-BIG', 'type' => 'inquiry',
            'description' => str_repeat('x', 17 * 1024)])->assertStatus(413);
    }

    public function test_s43_minimized_record_and_metadata_only_outbox(): void
    {
        $this->routeSenderToReceiver();
        $this->captureAndClose();
        $this->runAndDrain();
        $payload = DB::table('receiver_inbox')->sole()->payload;
        $this->assertStringContainsString('OR-0002', $payload);
        $this->assertStringNotContainsString('Private reason text', $payload);
        $this->assertStringNotContainsString('Tester', $payload);
        $this->assertStringNotContainsString('TXN-', $payload);
        $row = (array) DB::table('deliveries')->sole();
        $this->assertArrayNotHasKey('payload', $row);
        $this->assertStringNotContainsString('OR-0002', json_encode($row));
    }

    public function test_s37_s44_receiver_unavailable_is_retried_then_reviewed_then_recovered(): void
    {
        // One fake for the whole test: the receiver is "down" until $up is set.
        // (A second Http::fake() would not replace the first one.)
        $up = false;
        Http::fake(function (Request $r) use (&$up) {
            if (! $up) {
                throw new ConnectException('cURL error 7: Failed to connect', new Psr7Request('POST', 'https://receiver.test'));
            }
            $res = $this->postJson('/receiver/inbox', $r->data());

            return Http::response($res->json(), $res->status());
        });
        $this->captureAndClose();
        $this->runAndDrain();
        $item = ReviewItem::sole();
        $this->assertSame('RECEIVER_UNAVAILABLE', $item->error_code);
        $this->assertSame(3, $item->attempts);
        $this->assertSame(DailySummary::DELIVERY_FAILED, DailySummary::sole()->status);

        $up = true;
        $this->as('supervisor')->postJson("/api/review-items/{$item->id}/resolve", ['action' => 'retry', 'note' => 'Receiver restored'])->assertOk();
        $this->drainQueue();
        $this->assertSame(DailySummary::DELIVERED, DailySummary::sole()->status);
        $this->assertSame(1, DailySummary::sole()->version);
        $this->assertSame(1, DB::table('receiver_inbox')->count());
    }

    public function test_issue_w14l_003_a_different_summary_with_the_same_date_and_version_is_not_a_duplicate(): void
    {
        $this->routeSenderToReceiver();
        $this->captureAndClose();
        $this->runAndDrain();
        $first = DailySummary::sole();
        $this->assertSame(1, DB::table('receiver_inbox')->count());

        // Simulate a reset sender database: a new summary row (new ID) for the same date and version.
        DB::table('deliveries')->delete();
        $first->update(['id' => 'SUM-after-reset-0001', 'status' => DailySummary::GENERATED, 'delivered_at' => null, 'delivery_id' => null]);
        $this->as('supervisor')->postJson('/api/summaries/2026-10-26/run')->assertStatus(202);
        $this->drainQueue();

        $this->assertSame(2, DB::table('receiver_inbox')->count());
        $this->assertSame(1, DB::table('receiver_inbox')->where('idempotency_key', 'like', '%#SUM-after-reset-0001')->count());
    }

    public function test_s38_a_rejected_envelope_is_not_retried(): void
    {
        $this->routeSenderToReceiver();
        config(['dots.delivery_key' => base64_encode(random_bytes(32))]);   // sender holds the wrong key
        $this->captureAndClose();
        $this->runAndDrain();
        $item = ReviewItem::sole();
        $this->assertSame('DELIVERY_REJECTED', $item->error_code);
        $this->assertSame(1, $item->attempts);
        $this->assertSame(0, DB::table('receiver_inbox')->count());
    }

    public function test_s39_an_untrusted_certificate_is_permanent_and_nothing_is_sent(): void
    {
        Http::fake(fn () => throw new ConnectException('cURL error 60: SSL certificate problem: unable to get local issuer certificate',
            new Psr7Request('POST', 'https://receiver.test')));
        $this->captureAndClose();
        $this->runAndDrain();
        $item = ReviewItem::sole();
        $this->assertSame('DELIVERY_CERT_INVALID', $item->error_code);
        $this->assertSame(1, $item->attempts);
    }

    public function test_without_a_receiver_delivery_stays_simulated_as_in_week_13(): void
    {
        config(['dots.receiver_url' => null]);
        Http::fake();
        $this->captureAndClose();
        $this->runAndDrain();
        $this->assertSame('log-mailer', Delivery::sole()->channel);
        Http::assertNothingSent();
    }

    public function test_s40_artisan_refuses_to_start_with_a_short_key_and_does_not_print_it(): void
    {
        $short = base64_encode(str_repeat('k', 16));
        $result = Process::path(base_path())->env([
            'DOTS_RECEIVER_URL' => 'https://127.0.0.1:8444/',
            'DOTS_TLS_CA' => __FILE__,
            'DOTS_DELIVERY_KEY_ID' => 'live-1',
            'DOTS_DELIVERY_KEY' => $short,
        ])->run([PHP_BINARY, 'artisan', 'about', '--only=environment']);
        $this->assertFalse($result->successful());
        $out = $result->output().$result->errorOutput();
        $this->assertStringContainsString('must be exactly 32 bytes', $out);
        $this->assertStringNotContainsString($short, $out);
    }

    public function test_fault_injection_still_works_with_sealed_delivery(): void
    {
        $this->routeSenderToReceiver();
        FaultInjector::set('delivery', FaultInjector::TRANSIENT_ONCE);
        $this->captureAndClose();
        $this->runAndDrain();
        $this->assertSame(DailySummary::DELIVERED, DailySummary::sole()->status);
        $this->assertSame(1, DB::table('receiver_inbox')->count());
    }

    public function test_minimized_record_shape(): void
    {
        $this->captureAndClose();
        config(['dots.receiver_url' => null]);
        $this->runAndDrain();
        $m = SealedDelivery::minimized(DailySummary::sole(), 'k');
        $this->assertSame(['idempotencyKey', 'businessDate', 'version', 'totals', 'byCategory', 'amountCompleted', 'exceptions'], array_keys($m));
        $this->assertSame('k#'.DailySummary::sole()->id, $m['idempotencyKey']);
        $this->assertSame(['kind', 'reference', 'category'], array_keys($m['exceptions'][0]));
        $this->assertInstanceOf(KeyRing::class, KeyRing::parse('k1:'.base64_encode($this->key)));
    }
}
