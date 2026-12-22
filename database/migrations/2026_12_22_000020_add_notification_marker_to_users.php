<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The bell (slice 27a) stores only what a person has read: everything up to `notes_read_at`, plus single ones they opened
    // (event ids, newest 50). It sits on the user row, which auth already loads, so the marker costs no query.
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('notes_read_at')->nullable();
            $t->json('notes_read_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['notes_read_at', 'notes_read_ids']));
    }
};
