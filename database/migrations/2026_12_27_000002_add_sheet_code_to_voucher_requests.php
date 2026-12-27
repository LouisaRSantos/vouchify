<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The code the old app put in the sheet row when it was filed: both apps make a request's voucher with the same one.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->string('sheet_code', 20)->nullable()->after('row_hash');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropColumn('sheet_code');
        });
    }
};
