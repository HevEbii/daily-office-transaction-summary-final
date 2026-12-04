<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Week 14: the outbox records which sealed message carried a summary. Metadata only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $t) {
            $t->string('message_id', 60)->nullable()->after('channel');
            $t->string('key_id', 40)->nullable()->after('message_id');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $t) {
            $t->dropColumn(['message_id', 'key_id']);
        });
    }
};
