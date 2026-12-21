<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One voucher per DR (docs/vouchify-phase1.md): the unique dr_no and request_id are what stop a second code.
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('voucher_requests');
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('dr_no', 50)->unique();
            $table->string('code', 20)->nullable()->unique(); // null only when the DR has no usable number
            $table->decimal('amount', 12, 2);
            $table->string('shopify_discount_id', 64)->nullable()->unique(); // gid://shopify/DiscountCodeNode/..., text
            $table->enum('status', ['pending', 'active', 'used', 'failed'])->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable(); // why the last attempt failed
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->string('used_order_name', 20)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
