<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set by CheckDrInErp: confirmed, unconfirmed, unmapped or mismatch (docs/rules.md, Customers). Null: no BOS data, or imported.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->string('bos_code_status', 12)->nullable()->after('bos_cust_no');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropColumn('bos_code_status');
        });
    }
};
