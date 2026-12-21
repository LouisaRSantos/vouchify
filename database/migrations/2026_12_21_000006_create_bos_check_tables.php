<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The BOS lines behind a claim's amount, copied when it is checked so a later BOS change never changes an
        // approved amount. Only the lines with returns are kept.
        Schema::create('request_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('voucher_requests');
            $table->string('item_code', 50);
            $table->string('item_desc', 255)->nullable(); // from the BVAP item view, null when it has none
            $table->unsignedInteger('pcs');
            $table->decimal('price_per_pc', 12, 4);
            $table->decimal('amount', 12, 2);
        });

        // One row per background job run (docs/vouchify-phase1.md).
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->enum('status', ['running', 'done', 'failed'])->default('running');
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->index(['type', 'started_at']);
        });

        // Where a claim stands against BOS: pending (not checked), ok (auto-validated), no_match, no_data (DR not in
        // BOS), price_check (pieces match but a price per piece looks wrong). See docs/rules.md, BOS.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->enum('erp_status', ['pending', 'ok', 'no_match', 'no_data', 'price_check'])->default('pending')->after('auto_validated');
            $table->timestamp('erp_checked_at')->nullable()->after('erp_status');
            $table->index(['erp_status', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropIndex(['erp_status', 'stage']);
            $table->dropColumn(['erp_status', 'erp_checked_at']);
        });
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('request_lines');
    }
};
