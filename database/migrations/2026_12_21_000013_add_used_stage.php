<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The usage sync (SyncVoucherUsage) moves an issued request to used once its Shopify code is spent.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->enum('stage', ['filed', 'returned', 'endorsed', 'approved', 'issued', 'used', 'rejected', 'covered'])->default('filed')->change();
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->enum('stage', ['filed', 'returned', 'endorsed', 'approved', 'issued', 'rejected', 'covered'])->default('filed')->change();
        });
    }
};
