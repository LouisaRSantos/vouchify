<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The Audit logs screen (slice 23a) reads both logs by time; without these a period filter reads every row.
    public function up(): void
    {
        Schema::table('activity_logs', fn (Blueprint $t) => $t->index('created_at'));
        Schema::table('request_events', fn (Blueprint $t) => $t->index('created_at'));
    }

    public function down(): void
    {
        Schema::table('activity_logs', fn (Blueprint $t) => $t->dropIndex(['created_at']));
        Schema::table('request_events', fn (Blueprint $t) => $t->dropIndex(['created_at']));
    }
};
