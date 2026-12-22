<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Items screen (slice 19b) counts claims per item by grouping `request_lines` on `item_code`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_lines', fn (Blueprint $table) => $table->index('item_code'));
    }

    public function down(): void
    {
        Schema::table('request_lines', fn (Blueprint $table) => $table->dropIndex(['item_code']));
    }
};
