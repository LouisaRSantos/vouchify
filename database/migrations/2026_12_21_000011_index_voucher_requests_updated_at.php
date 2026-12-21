<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GET /api/pulse asks for the latest change of the requests a person can see, every 30 seconds per open tab.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->index('updated_at');
            $table->index(['account_specialist_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropIndex(['account_specialist_id', 'updated_at']);
            $table->dropIndex(['updated_at']);
        });
    }
};
