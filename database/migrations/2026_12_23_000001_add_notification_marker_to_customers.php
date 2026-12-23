<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The customer's bell (slice 35): the same read marker staff have on `users` (slice 27a), on the row auth already loads.
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->timestamp('notes_read_at')->nullable();
            $t->json('notes_read_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['notes_read_at', 'notes_read_ids']));
    }
};
