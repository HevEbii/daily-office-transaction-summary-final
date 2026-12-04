<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Week 17 (F-20): the receiver's tables had the same silent ON UPDATE CURRENT_TIMESTAMP on their first
 * NOT NULL TIMESTAMP column (see 2026_11_30_000001_keep_record_times_fixed). Redefined without it.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'receiver_inbox' => 'received_at',
        'receiver_seen_messages' => 'expires_at',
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

    public function down(): void
    {
        $this->apply(true);
    }
};
