<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for the Daily Office Transaction Summary workflow.
 * Unique indexes enforce duplicate prevention in the database itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('reference', 32)->unique();          // office receipt/request no. (stored upper-case)
            $t->string('type', 32);
            $t->string('category', 32);
            $t->string('status', 16)->index();              // pending | completed | failed
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('description', 200)->default('');
            $t->date('business_date')->index();
            $t->string('captured_by', 40);
            $t->string('failure_reason', 200)->nullable();
            $t->timestamp('captured_at');
            $t->timestamps();
        });

        Schema::create('daily_summaries', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->date('business_date')->unique();            // one summary per business date
            $t->unsignedInteger('version');
            $t->string('status', 20);                       // generated | delivered | delivery_failed | acknowledged
            $t->json('totals');
            $t->json('by_category');
            $t->decimal('amount_completed', 14, 2);
            $t->json('exceptions');
            $t->timestamp('generated_at');
            $t->string('generated_by', 40);
            $t->timestamp('delivered_at')->nullable();
            $t->string('delivery_id', 40)->nullable();
            $t->string('acknowledged_by', 40)->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->string('acknowledgement_note', 300)->nullable();
            $t->timestamps();
        });

        Schema::create('summary_runs', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('job', 32)->default('daily_summary');
            $t->date('business_date')->index();
            $t->string('trigger', 32);                      // schedule | catch_up | recovery | manual | manual_review_retry
            $t->string('correlation_id', 40)->index();
            $t->string('status', 16)->index();              // running | succeeded | failed | skipped | interrupted
            $t->string('stage', 16);                        // aggregate | deliver | none
            $t->string('plan', 16);                         // full | deliverOnly | skip
            $t->unsignedInteger('summary_version')->nullable(); // version this run produces or delivers
            $t->string('actor', 40);
            $t->string('outcome', 500)->nullable();
            $t->string('review_item_id', 40)->nullable();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('run_attempts', function (Blueprint $t) {
            $t->id();
            $t->string('summary_run_id', 40)->index();
            $t->string('stage', 16);
            $t->unsignedInteger('attempt');
            $t->string('outcome', 16);                      // running | succeeded | failed | interrupted
            $t->string('error_code', 40)->nullable();
            $t->string('error', 300)->nullable();
            $t->boolean('retryable')->nullable();
            $t->unsignedInteger('next_delay_ms')->nullable();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
        });

        Schema::create('review_items', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('summary_run_id', 40);
            $t->date('business_date')->index();
            $t->string('stage', 16);
            $t->string('error_code', 40);
            $t->string('message', 300);
            $t->unsignedInteger('attempts');
            $t->string('status', 16)->index();              // open | retried | dismissed
            $t->string('resolved_by', 40)->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('note', 200)->nullable();
            $t->timestamps();
        });

        // Simulated delivery outbox. The unique key makes delivery idempotent.
        Schema::create('deliveries', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('idempotency_key', 80)->unique();
            $t->string('summary_id', 40);
            $t->string('channel', 32);
            $t->string('recipient', 120);
            $t->string('subject', 160);
            $t->timestamp('sent_at');
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('actor', 40);
            $t->string('role', 16);
            $t->string('action', 40);
            $t->string('entity', 24);
            $t->string('entity_id', 40);
            $t->string('from_state', 24)->nullable();
            $t->string('to_state', 24)->nullable();
            $t->string('correlation_id', 40)->nullable();
            $t->timestamp('at');
        });

        // Demo fault injection, shared by the web server, worker and scheduler.
        Schema::create('demo_faults', function (Blueprint $t) {
            $t->string('stage', 16)->primary();             // aggregation | delivery
            $t->string('mode', 24);
            $t->timestamps();
        });

        // Small key/value settings (e.g. when automation started).
        Schema::create('app_settings', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->string('value', 200);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['app_settings', 'demo_faults', 'audit_logs', 'deliveries', 'review_items',
            'run_attempts', 'summary_runs', 'daily_summaries', 'transactions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
