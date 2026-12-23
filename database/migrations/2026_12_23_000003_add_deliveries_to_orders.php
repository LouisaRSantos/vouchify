<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Slice 34c: the DRs behind each Shopify order and when BOS says they were received, kept by SyncOrderDrs (docs/rules.md, Orders).
    public function up(): void
    {
        Schema::create('order_drs', function (Blueprint $t) {
            $t->id();
            $t->string('shopify_order_name', 20)->index(); // CRS45524
            $t->string('dr_no', 50);
            $t->date('received_on')->nullable(); // BOS dr_received_date; null until BOS has it (or while it is a future date)
            $t->decimal('delivered_value', 14, 2)->default(0); // price x (net + returned qty) over the DR's lines
            $t->dateTime('fetched_at');
            $t->unique(['shopify_order_name', 'dr_no']);
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->date('delivered_on')->nullable(); // the first DR received: "Delivered"
            $t->date('last_delivered_on')->nullable(); // the latest DR received: the report window counts from it
            $t->boolean('drs_complete')->default(false); // delivered value reached the subtotal: never asked again
            $t->dateTime('drs_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['delivered_on', 'last_delivered_on', 'drs_complete', 'drs_checked_at']));
        Schema::dropIfExists('order_drs');
    }
};
