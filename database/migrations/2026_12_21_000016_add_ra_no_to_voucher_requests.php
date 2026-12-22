<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The RA app's own number for a return (slice 10a). Unique: the same RA number posted twice is one request.
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->string('ra_no', 50)->nullable()->unique()->after('ticket_no');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_requests', function (Blueprint $table) {
            $table->dropUnique(['ra_no']);
            $table->dropColumn('ra_no');
        });
    }
};
