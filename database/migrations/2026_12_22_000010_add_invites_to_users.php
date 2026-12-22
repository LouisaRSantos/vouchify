<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Invite by email (slice 21b-1): a person can exist with no password until they set one from the emailed link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
        });

        Schema::table('users', function (Blueprint $table) {
            // waiting to be mailed (the job sends it, retries later by moving this forward); null when nothing is waiting
            $table->timestamp('invite_requested_at')->nullable()->after('last_login_at');
            // only the SHA-256 of the link's token is kept, never the token
            $table->string('invite_token_hash', 64)->nullable()->unique()->after('invite_requested_at');
            $table->timestamp('invite_expires_at')->nullable()->after('invite_token_hash');
            $table->unsignedTinyInteger('invite_attempts')->default(0)->after('invite_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['invite_token_hash']);
            $table->dropColumn(['invite_requested_at', 'invite_token_hash', 'invite_expires_at', 'invite_attempts']);
        });
    }
};
