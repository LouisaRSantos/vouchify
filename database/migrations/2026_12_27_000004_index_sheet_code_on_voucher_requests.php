<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Filing asks whether a Google Form request is already open on the delivery (docs/pilot.md), inside an insert: without an
    // index MySQL would lock every row it looks through.
    public function up(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->index('sheet_code'));
    }

    public function down(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->dropIndex(['sheet_code']));
    }
};
