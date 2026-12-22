<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer sign-in (slice 30a): a customer signs in with email + password or Google, like staff, on their own guard.
 * The password starts empty; the emailed 6-digit code on /welcome sets it. Only an HMAC of the code is kept, never the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('password')->nullable()->after('phone');
            $table->rememberToken()->after('password');
            $table->string('reset_code_hash', 64)->nullable()->after('remember_token');
            $table->timestamp('reset_code_at')->nullable()->after('reset_code_hash');
            $table->unsignedTinyInteger('reset_attempts')->default(0)->after('reset_code_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['password', 'remember_token', 'reset_code_hash', 'reset_code_at', 'reset_attempts']);
        });
    }
};
