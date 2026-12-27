<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the customer confirmed a request the RA app started for them; once (docs/rules.md, RA). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->timestamp('ra_confirmed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $table) => $table->dropColumn('ra_confirmed_at'));
    }
};
