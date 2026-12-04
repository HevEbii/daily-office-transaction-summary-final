<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Week 14: tables of the summary receiver, in its own database
 * (dots_week14_receiver, user dots_receiver; DR-13). Run with:
 *   php artisan migrate --env=receiver --path=database/migrations/receiver
 */
return new class extends Migration
{
    public function up(): void
    {
        // Message IDs already accepted. A row may be dropped once its message
        // has expired, because expiry is checked before replay.
        Schema::create('receiver_seen_messages', function (Blueprint $t) {
            $t->string('message_id', 60)->primary();
            $t->timestamp('expires_at')->index();
        });

        // Accepted summaries, one per sender idempotency key.
        Schema::create('receiver_inbox', function (Blueprint $t) {
            $t->id();
            $t->string('idempotency_key', 80)->unique();
            $t->string('message_id', 60);
            $t->string('key_id', 40);
            $t->json('payload');
            $t->timestamp('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receiver_inbox');
        Schema::dropIfExists('receiver_seen_messages');
    }
};
