<?php

namespace Tests\Feature;

use App\Domain\BusinessCalendar;
use App\Models\Transaction;
use Carbon\Carbon;
use Tests\TestCase;

/** Capture, classification, cutoff, validation, duplicates, roles, error envelope. */
class TransactionApiTest extends TestCase
{
    public function test_before_cutoff_belongs_to_today_at_or_after_cutoff_to_tomorrow(): void
    {
        $tz = config('app.timezone');
        $this->assertSame('2026-10-26', BusinessCalendar::businessDateFor(Carbon::parse('2026-10-26 16:59', $tz)));
        $this->assertSame('2026-10-27', BusinessCalendar::businessDateFor(Carbon::parse('2026-10-26 17:00', $tz)));
    }

    public function test_valid_transaction_is_stored_and_classified(): void
    {
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'or-0100', 'type' => 'refund', 'amount' => 10])
            ->assertCreated()
            ->assertJson(['reference' => 'OR-0100', 'category' => 'Cashiering', 'status' => 'pending',
                'businessDate' => '2026-10-26', 'replayed' => false])
            ->assertHeader('X-Request-Id');
        $this->assertDatabaseHas('transactions', ['reference' => 'OR-0100', 'category' => 'Cashiering']);
    }

    public function test_invalid_input_is_rejected_with_field_errors_and_nothing_is_stored(): void
    {
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'x', 'type' => 'payment'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['reference', 'amount']]]]);
        $this->assertSame(0, Transaction::count());
    }

    public function test_same_reference_replays_and_different_details_conflict(): void
    {
        $first = $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0001', 'type' => 'payment', 'amount' => 250])->json('id');
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'or-0001', 'type' => 'payment', 'amount' => 250])
            ->assertOk()->assertJson(['id' => $first, 'replayed' => true]);
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0001', 'type' => 'payment', 'amount' => 999])
            ->assertStatus(409)->assertJsonPath('error.code', 'DUPLICATE_REFERENCE');
        $this->assertSame(1, Transaction::count());
    }

    public function test_missing_identity_is_401_and_wrong_role_is_403(): void
    {
        $this->postJson('/api/transactions', [])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->as('supervisor')->postJson('/api/transactions', ['reference' => 'OR-0002', 'type' => 'inquiry'])
            ->assertStatus(403)->assertJsonPath('error.details.allowedRoles', ['staff', 'admin']);
        $this->as('staff')->putJson('/api/dev/faults', ['delivery' => 'permanent'])->assertStatus(403);
    }

    public function test_status_change_rules(): void
    {
        $id = $this->as('staff')->postJson('/api/transactions', ['reference' => 'DR-0003', 'type' => 'document_request'])->json('id');
        $this->as('staff')->patchJson("/api/transactions/{$id}/status", ['status' => 'failed'])
            ->assertStatus(422)->assertJsonPath('error.details.fields.failureReason', 'Required when status is failed.');
        $this->as('staff')->patchJson("/api/transactions/{$id}/status", ['status' => 'failed', 'failureReason' => 'No valid ID'])
            ->assertOk()->assertJson(['status' => 'failed', 'failureReason' => 'No valid ID']);
        $this->as('staff')->patchJson("/api/transactions/{$id}/status", ['status' => 'completed'])
            ->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $id, 'from_state' => 'pending', 'to_state' => 'failed']);
    }

    public function test_malformed_body_unknown_route_and_oversized_body_use_the_error_envelope(): void
    {
        $this->as('staff')->call('POST', '/api/transactions', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ROLE' => 'staff', 'HTTP_X_ACTOR' => 'T'], '{not json')
            ->assertStatus(400)->assertJsonPath('error.code', 'BAD_REQUEST');
        $this->getJson('/api/nothing-here')->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        $this->as('staff')->postJson('/api/transactions', ['reference' => 'OR-0004', 'type' => 'inquiry', 'description' => str_repeat('a', 17000)])
            ->assertStatus(413);
    }

    public function test_demo_tools_disappear_when_disabled(): void
    {
        config(['dots.dev_tools' => false]);
        $this->as('admin')->getJson('/api/dev/faults')->assertStatus(404);
    }
}
