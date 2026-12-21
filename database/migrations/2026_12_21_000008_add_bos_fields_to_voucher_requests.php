<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What BOS showed for the DR at the last check: the request screen sets it beside what was typed.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->date('bos_received_date')->nullable()->after('erp_checked_at');
            $table->string('bos_cust_no', 50)->nullable()->after('bos_received_date');
        });

        // Claims checked before these columns existed: take the values from their latest check event.
        DB::table('request_events')->where('action', 'erp_checked')->orderBy('id')->select('request_id', 'meta')->each(function ($event) {
            $meta = json_decode($event->meta ?? '[]', true) ?: [];
            DB::table('voucher_requests')->where('id', $event->request_id)->update([
                'bos_received_date' => isset($meta['bos_received_date']) ? substr($meta['bos_received_date'], 0, 10) : null,
                'bos_cust_no' => isset($meta['bos_customer_codes'][0]) ? substr($meta['bos_customer_codes'][0], 0, 50) : null,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropColumn(['bos_received_date', 'bos_cust_no']);
        });
    }
};
