<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A hash of the sheet row, so a re-run only writes the rows that changed (slice 12b).
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->char('row_hash', 32)->nullable()->after('legacy_form_id');
        });

        // The issue types become the old sheet's, so imported rows match exactly. A fresh install is seeded instead.
        if (DB::table('issue_types')->exists()) {
            DB::table('issue_types')->where('code', 'underserved')->update(['code' => 'un_served', 'name' => 'Un-served']);
            DB::table('issue_types')->where('code', 'breakages')->update(['is_active' => false]); // kept: old requests may use it
            foreach (['wrong_sku_delivered' => 'Wrong SKU delivered', 'underweight' => 'Underweight'] as $code => $name) {
                if (! DB::table('issue_types')->where('code', $code)->exists()) {
                    DB::table('issue_types')->insert(['code' => $code, 'name' => $name, 'is_active' => true]);
                }
            }
            Cache::forget('list:issue_types');
        }
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropColumn('row_hash');
        });
    }
};
