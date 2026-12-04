<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Week 17 (people's UAT finding F-20, 2026-11-30). With explicit_defaults_for_timestamp off (the XAMPP
 * MariaDB 10.4 default), the first NOT NULL TIMESTAMP column of each table was created with
 * ON UPDATE CURRENT_TIMESTAMP, so any later change to the row moved it: a status change moved the capture
 * time, an acknowledgement moved the "Generated" time, and audit times could move. Each column is
 * redefined with an explicit default and no automatic update. Data already overwritten cannot be
 * recovered from the row itself; the audit trail kept the original event times.
 */
return new class extends Migration
{
    /** table => column */
    private const COLUMNS = [
        'transactions' => 'captured_at',
        'daily_summaries' => 'generated_at',
        'summary_runs' => 'started_at',
        'run_attempts' => 'started_at',
        'deliveries' => 'sent_at',
        'audit_logs' => 'at',
    ];

    private function apply(bool $automatic): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach (self::COLUMNS as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP"
                    .($automatic ? ' ON UPDATE CURRENT_TIMESTAMP' : ''));
            }
        }
    }

    public function up(): void
    {
        $this->apply(false);
    }

    /** Restores the previous (faulty) definition, so the release can be rolled back (DC-03). */
    public function down(): void
    {
        $this->apply(true);
    }
};
