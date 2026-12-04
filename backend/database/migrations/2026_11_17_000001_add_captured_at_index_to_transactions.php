<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Week 16 (ISSUE-005): the Transactions screen's "All dates" list is
 * ORDER BY captured_at DESC LIMIT 500. With no index on captured_at, MySQL read and
 * sorted the whole table: p95 46 ms at 100 rows, 355 ms at 300,000 (volume test V on
 * release A, docs/week16/PERFORMANCE_RESULTS.md). With the index it reads the newest
 * 500 rows in order. Adding or dropping it changes no data, so the migration can be
 * rolled back safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $t) {
            $t->index('captured_at', 'transactions_captured_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $t) {
            $t->dropIndex('transactions_captured_at_index');
        });
    }
};
