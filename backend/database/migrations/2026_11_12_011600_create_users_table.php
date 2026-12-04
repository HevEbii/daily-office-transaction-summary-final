<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Week 14: sign-in accounts. The password column holds an Argon2id hash
 * (DR-07); the role is decided here, never by the client (DR-08).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('username', 40)->unique();
            $t->string('display_name', 60);
            $t->string('role', 16);                 // staff | supervisor | admin
            $t->string('password');                 // $argon2id$... (never plaintext)
            $t->timestamp('disabled_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
