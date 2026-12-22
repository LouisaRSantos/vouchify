<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The BOS (ERP) codes under each customer: docs/vouchify-phase1.md, customer_bos_codes.
        Schema::create('customer_bos_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('bos_cust_no', 50)->unique(); // dr_cust_no in net_delivered; one code belongs to one customer
            $table->string('branch_name', 150)->nullable();
            $table->boolean('is_mother')->default(false);
            $table->enum('source', ['history', 'manual', 'sync'])->default('history');
            $table->timestamp('confirmed_at')->nullable(); // codes from history start unconfirmed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_bos_codes');
    }
};
