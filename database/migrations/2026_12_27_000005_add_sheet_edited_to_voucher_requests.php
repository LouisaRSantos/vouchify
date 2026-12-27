<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A Google Form request whose details the account specialist edited, until the sheet shows them (docs/pilot.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->boolean('sheet_edited')->default(false));
    }

    public function down(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->dropColumn('sheet_edited'));
    }
};
