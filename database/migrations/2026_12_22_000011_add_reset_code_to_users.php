<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forgot password (slice 21c): the emailed 6-digit code lives on the user row, so one guarded UPDATE checks and spends it.
 * Only an HMAC of the code is kept, never the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('reset_code_hash', 64)->nullable()->after('invite_attempts');
            $table->timestamp('reset_code_at')->nullable()->after('reset_code_hash');
            $table->unsignedTinyInteger('reset_attempts')->default(0)->after('reset_code_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['reset_code_hash', 'reset_code_at', 'reset_attempts']);
        });
    }
};
