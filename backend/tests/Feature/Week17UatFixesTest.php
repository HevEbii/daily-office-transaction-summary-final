<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Week 17 (UAT finding F-04): the audit trail can be filtered by entity, so the app can show one
 * transaction's history. Written and run before the change; it failed then (the filter was ignored).
 * All data is fictional.
 */
class Week17UatFixesTest extends TestCase
{
    private function signIn(string $username, string $role): string
    {
        User::create(['username' => $username, 'display_name' => ucfirst($role).' Fictional', 'role' => $role,
            'password' => 'fictional-password-17']);
        $r = $this->call('POST', '/api/auth/login', [], [], [], $this->server(),
            json_encode(['username' => $username, 'password' => 'fictional-password-17']));

        return $r->json('token');
    }

    private function server(?string $token = null): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTPS' => 'on']
            + ($token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : []);
    }

    public function test_ut17_01_audit_filtered_by_entity_shows_one_transactions_history(): void
    {
        $staff = $this->signIn('f17.staff', 'staff');
        $super = $this->signIn('f17.super', 'supervisor');
        $ids = [];
        foreach (['UAT-T17-01', 'UAT-T17-02'] as $ref) {
            $ids[] = $this->call('POST', '/api/transactions', [], [], [], $this->server($staff),
                json_encode(['reference' => $ref, 'type' => 'inquiry']))->json('id');
        }
        $this->call('PATCH', "/api/transactions/{$ids[0]}/status", [], [], [], $this->server($staff),
            json_encode(['status' => 'completed']))->assertOk();

        $r = $this->call('GET', '/api/audit?entityId='.$ids[0], [], [], [], $this->server($super))->assertOk();
        $items = $r->json('items');
        $this->assertCount(2, $items, 'captured + status changed, and nothing about the other transaction');
        $this->assertSame(['transaction.status_changed', 'transaction.captured'], array_column($items, 'action'));
        $this->assertSame('Staff Fictional', $items[0]['actor']);
        $this->assertSame(['pending', 'completed'], [$items[0]['from'], $items[0]['to']]);

        // Bad values are refused, not ignored; staff still cannot read the audit trail.
        $this->call('GET', '/api/audit?entityId='.str_repeat('x', 41), [], [], [], $this->server($super))->assertStatus(422);
        $this->call('GET', '/api/audit?entityId=TXN%27%20OR%201', [], [], [], $this->server($super))->assertStatus(422);
        $this->call('GET', '/api/audit?entityId='.$ids[0], [], [], [], $this->server($staff))->assertStatus(403);
        // Without the filter, the whole recent trail as before.
        $this->assertCount(3, $this->call('GET', '/api/audit', [], [], [], $this->server($super))->json('items'));
    }

    /**
     * UT17-02 (people's UAT finding F-20, 2026-11-30): on MariaDB/MySQL with explicit_defaults_for_timestamp
     * off, the first NOT NULL TIMESTAMP column of a table silently gets ON UPDATE CURRENT_TIMESTAMP. No table
     * of the application or the receiver may have such a column: record times must never move by themselves.
     */
    public function test_ut17_02_no_timestamp_column_changes_itself_on_update(): void
    {
        $db = \Illuminate\Support\Facades\DB::getDatabaseName();
        $moving = \Illuminate\Support\Facades\DB::select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND EXTRA LIKE '%on update%'", [$db]);
        $this->assertSame([], array_map(fn ($r) => "{$r->t}.{$r->c}", $moving));
    }

    /**
     * UT17-03 (F-20, what the tester saw): changing a transaction's status kept its status but moved its
     * capture time, and acknowledging a summary moved its "Generated" time. The clock here is frozen
     * (Carbon), while ON UPDATE uses the database's real clock, so any automatic change is visible.
     */
    public function test_ut17_03_status_change_and_acknowledgement_keep_the_original_times(): void
    {
        $id = $this->as('staff')->postJson('/api/transactions', ['reference' => 'UAT-T17-03', 'type' => 'inquiry'])
            ->assertCreated()->json('id');
        $captured = \Illuminate\Support\Facades\DB::table('transactions')->where('id', $id)->value('captured_at');
        $auditAt = \Illuminate\Support\Facades\DB::table('audit_logs')->where('entity_id', $id)->value('at');

        $this->at('2026-10-26 10:30');
        $this->as('staff')->patchJson("/api/transactions/{$id}/status", ['status' => 'completed'])->assertOk();
        $this->assertSame($captured, \Illuminate\Support\Facades\DB::table('transactions')->where('id', $id)->value('captured_at'));
        $this->assertSame($auditAt, \Illuminate\Support\Facades\DB::table('audit_logs')->where('entity_id', $id)->orderBy('id')->value('at'));

        \Illuminate\Support\Facades\DB::table('daily_summaries')->insert([
            'id' => 'SUM-UT17-03', 'business_date' => '2026-10-25', 'version' => 1, 'status' => 'delivered',
            'totals' => '{"total":0,"completed":0,"pending":0,"failed":0}', 'by_category' => '{}', 'amount_completed' => 0,
            'exceptions' => '[]', 'generated_at' => '2026-10-25 17:00:05', 'generated_by' => 'scheduler',
            'delivered_at' => '2026-10-25 17:00:06',
        ]);
        $this->as('supervisor')->postJson('/api/summaries/2026-10-25/acknowledge', ['note' => 'UT17-03'])->assertOk();
        $this->assertSame('2026-10-25 17:00:05',
            (string) \Illuminate\Support\Facades\DB::table('daily_summaries')->where('id', 'SUM-UT17-03')->value('generated_at'));
    }

    /**
     * UT17-04 (finding F-25, seen while preparing the people's session on 2026-11-30): MySQL stopped during a
     * tick, the overlap lock stayed behind, and every later tick was skipped. Laravel's default lock lasts
     * 24 hours; the same fix as main's b206f03 (Week 13 ISSUE-011) makes it expire after 2 minutes.
     */
    public function test_ut17_04_a_tick_cut_off_mid_way_cannot_block_the_scheduler_for_long(): void
    {
        $tick = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'dots-tick');
        $this->assertNotNull($tick);
        $this->assertTrue($tick->withoutOverlapping);
        $this->assertLessThanOrEqual(2, $tick->expiresAt, 'lock lifetime in minutes');
    }
}
