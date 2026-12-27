<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who moved a Google Form request last (docs/pilot.md): null = the old app; `due` = Vouchify, still to be written to
        // the sheet; `sent` = Vouchify, written.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->string('sheet_state', 4)->nullable()->after('sheet_code');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropColumn('sheet_state');
        });
    }
};
