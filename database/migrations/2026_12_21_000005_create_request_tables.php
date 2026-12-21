<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The customer masterlist. Filing creates a row from a typed name and email; the Shopify customer ID is
        // matched in later (slice 11) because Shopify is the real masterlist.
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('email', 190)->unique();
            $table->string('shopify_customer_id', 32)->nullable()->unique(); // text, never a number
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->foreignId('account_specialist_id')->nullable()->constrained('users');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        // One claim on one DR (docs/vouchify-phase1.md).
        Schema::create('voucher_requests', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_no', 30)->unique(); // RTV-<order digits>-<DR digits>, see VoucherRequest::ticketFor
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('dr_no', 50)->index();
            // The DR of a customer-filed request, null for RA and imported ones. Its unique index is what makes a
            // DR fileable once, ever, without a check query first (docs/rules.md, Requests).
            $table->string('customer_dr', 50)->nullable()->unique();
            $table->string('shopify_order_name', 20)->nullable();
            $table->date('dr_date');
            $table->unsignedInteger('issue_type_id');
            $table->unsignedInteger('pcs_claimed');
            $table->unsignedInteger('pcs_erp')->nullable();
            $table->decimal('amount_computed', 12, 2)->default(0);
            $table->decimal('amount_approved', 12, 2)->nullable();
            $table->enum('source', ['customer', 'ra', 'import'])->default('customer');
            $table->enum('stage', ['filed', 'returned', 'endorsed', 'approved', 'issued', 'rejected', 'covered'])->default('filed');
            $table->boolean('auto_validated')->default(false);
            $table->foreignId('account_specialist_id')->nullable()->constrained('users');
            $table->foreignId('endorsed_by')->nullable()->constrained('users');
            $table->timestamp('endorsed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('covered_by_id')->nullable();
            $table->text('remarks')->nullable(); // staff to customer
            $table->text('notes')->nullable(); // customer's own words: what went wrong, anything else
            $table->string('legacy_form_id', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('issue_type_id')->references('id')->on('issue_types');
            $table->foreign('covered_by_id')->references('id')->on('voucher_requests');
            $table->index('stage');
        });

        // Every state change of a request. Rows are never updated or deleted.
        Schema::create('request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('voucher_requests');
            $table->enum('actor_type', ['customer', 'staff', 'system']);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 40);
            $table->string('from_stage', 20)->nullable();
            $table->string('to_stage', 20)->nullable();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_events');
        Schema::dropIfExists('voucher_requests');
        Schema::dropIfExists('customers');
    }
};
