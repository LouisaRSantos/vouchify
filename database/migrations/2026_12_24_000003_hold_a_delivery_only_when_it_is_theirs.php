<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA-07: `dr_key` is the delivery a claim names (VoucherCode::key), one per customer. `customer_dr` is now only set while the claim
 * holds that delivery (docs/rules.md, Requests, Who holds a delivery). Today's claims keep holding theirs, except the rejected ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $t) => $t->string('dr_key', 50)->nullable()->after('customer_dr'));
        DB::table('voucher_requests')->whereNotNull('customer_dr')->update(['dr_key' => DB::raw('customer_dr')]);
        DB::table('voucher_requests')->where('stage', 'rejected')->whereNotNull('customer_dr')->update(['customer_dr' => null]);
        Schema::table('voucher_requests', fn (Blueprint $t) => $t->unique(['dr_key', 'customer_id']));
        Schema::table('order_drs', fn (Blueprint $t) => $t->index('dr_no'));
    }

    /** The rejected claims take their delivery back where nobody else holds it; an unproven one has no place in the old column. */
    public function down(): void
    {
        $held = DB::table('voucher_requests')->whereNotNull('customer_dr')->pluck('customer_dr')->flip();
        foreach (DB::table('voucher_requests')->whereNull('customer_dr')->whereNotNull('dr_key')->orderBy('id')->get(['id', 'dr_key']) as $r) {
            if (! $held->has($r->dr_key)) {
                DB::table('voucher_requests')->where('id', $r->id)->update(['customer_dr' => $r->dr_key]);
                $held->put($r->dr_key, true);
            }
        }
        Schema::table('order_drs', fn (Blueprint $t) => $t->dropIndex(['dr_no']));
        Schema::table('voucher_requests', function (Blueprint $t) {
            $t->dropUnique(['dr_key', 'customer_id']);
            $t->dropColumn('dr_key');
        });
    }
};
