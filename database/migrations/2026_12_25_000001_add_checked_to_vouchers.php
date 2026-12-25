<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // An admin marks a voucher with an unusual amount as looked at (Vouchers, "Needs a look"). Both stay empty until then.
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('looked_by')->nullable()->after('checked_at'); // not checked_at: that is the usage sync's
            $table->timestamp('looked_at')->nullable()->after('looked_by');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', fn (Blueprint $table) => $table->dropColumn(['looked_by', 'looked_at']));
    }
};
