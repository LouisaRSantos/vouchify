<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Guide (docs/design.md, Guide): when each account saw it (empty = not yet, so it starts by itself) and its language. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'customers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dateTime('walkthrough_seen_at')->nullable();
                $t->char('walkthrough_lang', 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['users', 'customers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['walkthrough_seen_at', 'walkthrough_lang']));
        }
    }
};
